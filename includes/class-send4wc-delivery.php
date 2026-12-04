<?php
/**
 * Queue, send, and retry. The only path an order event takes to Send4.
 *
 * @package Send4WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Queue first, send from the worker.
 */
class Send4WC_Delivery {

	/**
	 * Seconds one queue run may spend sending, filterable as
	 * `send4wc_queue_time_budget`. A third of WP-Cron's 60 second lock, leaving
	 * room for the one request still in flight when the budget runs out.
	 */
	const TIME_BUDGET = 20;

	/**
	 * Action Scheduler hook that drains the queue right after an enqueue.
	 */
	const ASYNC_HOOK = 'send4wc_send_now';

	/**
	 * Put an order event on the queue and ask for it to be sent soon.
	 *
	 * Runs inside whatever request changed the order — a checkout, the admin's
	 * order screen, a payment gateway's callback — so it does no network call
	 * and never throws.
	 *
	 * @param array  $envelope The reference Send4WC_Order_Payload::reference() made.
	 * @param string $topic    `order.status.<status>`.
	 * @return bool True when the event is on the queue.
	 */
	public static function queue( array $envelope, $topic ): bool {
		// A row is always some connection's. Without one there is nowhere to
		// send it, and nothing is lost: Send4 asked for no topic.
		if ( ! Send4WC_Settings::has_credentials() ) {
			return false;
		}

		$id = Send4WC_Queue::enqueue( $envelope, $topic );

		// The table can be missing when the schema install failed on activation,
		// or someone dropped it. Created once here rather than losing the event.
		if ( false === $id ) {
			Send4WC_Queue::install();
			$id = Send4WC_Queue::enqueue( $envelope, $topic );
		}

		$context = array(
			'topic'    => $topic,
			'event_id' => isset( $envelope['event']['id'] ) ? (string) $envelope['event']['id'] : '',
		);

		if ( false === $id ) {
			Send4WC_Settings::record_delivery(
				'failed',
				__( 'An order event could not be queued: the queue table is missing or not writable.', 'send4-for-woocommerce' )
			);
			Send4WC_Logger::log( 'error', 'The order event could not be queued: it is lost.', $context );

			return false;
		}

		Send4WC_Logger::log( 'info', 'Order event queued for Send4.', $context );
		self::schedule_send();

		return true;
	}

	/**
	 * Ask for the queue to be worked soon, outside this request.
	 *
	 * Action Scheduler (part of WooCommerce) starts its async runner at the end
	 * of a wp-admin request, at most once a minute, so a status changed on the
	 * order screen goes within seconds. From a checkout or a gateway callback
	 * the action waits for Action Scheduler's own WP-Cron run: about a minute
	 * on a store with traffic. The plugin's every-minute event is the safety
	 * net for a site where neither happens, and carries the retries.
	 *
	 * @return void
	 */
	public static function schedule_send(): void {
		Send4WC_Cron::ensure_scheduled();

		if ( ! function_exists( 'as_enqueue_async_action' ) || ! function_exists( 'as_has_scheduled_action' ) ) {
			return;
		}

		if ( as_has_scheduled_action( self::ASYNC_HOOK, array(), 'send4wc' ) ) {
			return;
		}

		as_enqueue_async_action( self::ASYNC_HOOK, array(), 'send4wc' );
	}

	/**
	 * Work the queue. Called by Action Scheduler, WP-Cron, the dashboard and WP-CLI.
	 *
	 * Built for the moment it matters most, which is an outage: the token is
	 * exchanged once for the whole run (sign-in is rate limited to ten a
	 * minute), each row is claimed before it is sent so an overlapping run
	 * cannot send it too, and the run stops at the first sign Send4 is down
	 * or once TIME_BUDGET is spent, rather than spending a timeout on every row.
	 *
	 * @param int $limit Rows fetched at a time. A run goes on to the next batch
	 *                   while the last one was full, until one of the above stops it.
	 * @return array{attempted:int,delivered:int,failed:int}
	 */
	public static function process_queue( $limit = 20 ): array {
		$summary = array(
			'attempted' => 0,
			'delivered' => 0,
			'failed'    => 0,
		);

		if ( ! Send4WC_Settings::has_credentials() ) {
			// Nothing can be sent, but a pending row must keep the event alive
			// for the moment the site is reconnected.
			self::unschedule_when_idle();

			return $summary;
		}

		// Orders are read through WooCommerce. With it not loaded — deactivated
		// outside the Plugins screen, or its folder gone after a failed update —
		// no event can be built, so the rows wait for it untouched.
		if ( ! function_exists( 'wc_get_order' ) ) {
			return $summary;
		}

		// Rows queued under another API client belong to another workspace.
		// Send4 dedupes per client, so sending one here would be accepted as
		// an order of the wrong account. Parked, never sent; retention
		// deletes it like any other dead letter.
		$quarantined = Send4WC_Queue::quarantine_foreign(
			Send4WC_Queue::current_client_id(),
			__( 'Queued while this site was connected to a different Send4 account, so it was not sent to this one.', 'send4-for-woocommerce' )
		);

		if ( $quarantined > 0 ) {
			Send4WC_Logger::log(
				'warning',
				'Queued order events from a previous Send4 connection were set aside, not sent.',
				array( 'count' => $quarantined )
			);
		}

		$rows = Send4WC_Queue::due( $limit );

		if ( empty( $rows ) ) {
			self::unschedule_when_idle();

			return $summary;
		}

		$client  = new Send4WC_Api_Client();
		$token   = $client->token();
		$failure = null;

		if ( is_wp_error( $token ) ) {
			$failure = $client->result_from_token_error( $token );

			if ( $failure->is_retryable() ) {
				// Send4 is down or rate limiting sign-in. Every row would fail
				// the same way, and each one would cost an exchange and an
				// attempt; leave them exactly as they are for the next run.
				// While a Retry-After runs no request was made at all, and
				// that was logged when Send4 asked for it.
				if ( 'send4wc_sign_in_cooldown' === $token->get_error_code() ) {
					return $summary;
				}

				Send4WC_Logger::log(
					'warning',
					'Could not sign in to Send4; queued order events left for the next run.',
					array(
						'code'  => $failure->code,
						'error' => $failure->message,
					)
				);

				return $summary;
			}
		}

		$started = microtime( true );

		/**
		 * Seconds one queue run may spend sending before it leaves the rest.
		 *
		 * @param int $budget Seconds. Default Send4WC_Delivery::TIME_BUDGET.
		 */
		$budget = (float) apply_filters( 'send4wc_queue_time_budget', self::TIME_BUDGET );

		// Batch after batch while there is more due: see due_rows(). The two
		// breaks below are what end a run early.
		foreach ( self::due_rows( $rows, (int) $limit ) as $row ) {
			// Checked before every row but the first, so a run always makes
			// progress however small the budget.
			if ( $summary['attempted'] > 0 && ( microtime( true ) - $started ) >= $budget ) {
				break;
			}

			if ( Send4WC_Queue::exhausted( $row ) ) {
				// Claimed ten times and never recorded: PHP stopped on it each
				// time. Parked before it stops this run as well.
				$message = __( 'The site ran out of memory or time each time it tried to send this order event, so it gave up. Resend it once the cause is fixed.', 'send4-for-woocommerce' );

				Send4WC_Queue::give_up( $row, $message );
				Send4WC_Settings::record_delivery( 'failed', $message );
				Send4WC_Logger::log(
					'error',
					'Order event given up: the worker stopped every time it was sent.',
					array(
						'topic'    => $row->topic,
						'event_id' => $row->event_id,
					)
				);
				++$summary['failed'];
				continue;
			}

			if ( ! Send4WC_Queue::claim( $row ) ) {
				// Another run took it between our SELECT and now.
				continue;
			}

			++$summary['attempted'];

			try {
				$result = self::attempt( $row, $client, $failure );
			} catch ( Throwable $error ) {
				// Building an event runs code this plugin does not control: a
				// filter on the event, WooCommerce's getters and whatever is
				// hooked on those. What it throws is this row's failure and
				// costs it an attempt; it must not end the run for the rows
				// behind it, or come back uncounted every time the lease ends.
				self::record_thrown( $row, $error );
				++$summary['failed'];
				continue;
			}

			if ( is_wp_error( $result ) && Send4WC_Order_Payload::SUPERSEDED === $result->get_error_code() ) {
				// Nothing went wrong: the order moved on first, and the event for
				// where it is now says what this one no longer can. Dropped, not
				// parked, so it is neither counted as a failure nor offered for
				// resending.
				Send4WC_Queue::delete( (int) $row->id );
				Send4WC_Logger::log(
					'info',
					'Order event not sent: the order has been cancelled or reopened since.',
					array(
						'topic'    => $row->topic,
						'event_id' => $row->event_id,
					)
				);
				continue;
			}

			if ( is_wp_error( $result ) ) {
				Send4WC_Queue::record_permanent_failure( $row, $result->get_error_message() );
				Send4WC_Settings::record_delivery( 'failed', $result->get_error_message() );
				Send4WC_Logger::log(
					'warning',
					'Order event not sent: ' . $result->get_error_code(),
					array(
						'topic'    => $row->topic,
						'event_id' => $row->event_id,
					)
				);
				++$summary['failed'];
				continue;
			}

			$context = array(
				'topic'    => $row->topic,
				'event_id' => $row->event_id,
				'attempt'  => (int) $row->attempts + 1,
				'code'     => $result->code,
			);

			if ( $result->is_final() ) {
				$status = self::final_status( $result );

				Send4WC_Queue::delete( (int) $row->id );
				Send4WC_Settings::record_delivery( $status, $result->message );
				$context['status'] = $status;
				Send4WC_Logger::log( 'info', 'Order event delivered to Send4.', $context );
				++$summary['delivered'];
				continue;
			}

			$context['error'] = $result->message;

			if ( Send4WC_Api_Result::PERMANENT === $result->outcome ) {
				Send4WC_Queue::record_permanent_failure( $row, $result->message );
				Send4WC_Settings::record_delivery( 'failed', $result->message );
				$context['status'] = 'failed';
				Send4WC_Logger::log( 'error', 'Order event rejected; it will not be retried.', $context );
				++$summary['failed'];
				continue;
			}

			$status = Send4WC_Queue::record_failure( $row, $result->message, $result->retry_after );
			++$summary['failed'];

			if ( Send4WC_Queue::STATUS_FAILED === $status ) {
				Send4WC_Settings::record_delivery( 'failed', $result->message );
				$context['status'] = 'failed';
				Send4WC_Logger::log(
					'error',
					sprintf( 'Order event still failing; giving up after %d attempts.', Send4WC_Queue::MAX_ATTEMPTS ),
					$context
				);
			} else {
				Send4WC_Settings::record_delivery( 'queued', $result->message );
				$context['status'] = 'queued';
				Send4WC_Logger::log( 'warning', 'Order event not delivered yet; rescheduled.', $context );
			}

			// Unreachable, down, or telling us to slow down: the rows behind
			// this one would get the same answer, each after its own timeout.
			// …except when only this order was busy: Send4 answered, and the
			// rows behind it are other orders.
			if ( ! $result->order_busy && ( 0 === $result->code || 429 === $result->code || $result->code >= 500 ) ) {
				break;
			}
		}

		self::unschedule_when_idle();

		return $summary;
	}

	/**
	 * The due rows, a batch at a time, for as long as there are more.
	 *
	 * Every order event goes through the queue, so a bulk change of status is
	 * as many rows as it has orders, and one batch a minute would keep the
	 * last of those buyers waiting. A full batch means more may be due, so the
	 * next one is fetched when the caller comes back for it. The caller stops
	 * coming back once its time is spent or Send4 stops answering.
	 *
	 * A row is handed out once per run. One that turns up again in a later
	 * batch is still due because it could not be claimed or recorded, and
	 * handing it out again would never end.
	 *
	 * @param array<int,object> $rows  The first batch, already fetched.
	 * @param int               $limit Rows per batch.
	 * @phpstan-param array<int,Send4WCQueueRow> $rows
	 * @return Generator<int,object>
	 * @phpstan-return Generator<int,Send4WCQueueRow>
	 */
	private static function due_rows( array $rows, $limit ): Generator {
		$seen = array();

		while ( ! empty( $rows ) ) {
			$fresh = 0;

			foreach ( $rows as $row ) {
				if ( isset( $seen[ $row->id ] ) ) {
					continue;
				}

				$seen[ $row->id ] = true;
				++$fresh;

				yield $row;
			}

			$rows = $fresh > 0 && count( $rows ) >= $limit ? Send4WC_Queue::due( $limit ) : array();
		}
	}

	/**
	 * Build one row's event and send it.
	 *
	 * The queue holds a reference; the event is built from the order as it is
	 * now (see Send4WC_Order_Payload).
	 *
	 * @param object                  $row     Queue row, already claimed.
	 * @phpstan-param Send4WCQueueRow $row
	 * @param Send4WC_Api_Client      $client  The client holding this run's token.
	 * @param Send4WC_Api_Result|null $failure The answer every row gets when sign-in
	 *                                         failed for good, null otherwise.
	 * @return Send4WC_Api_Result|WP_Error Send4's answer, or why there was no event to send.
	 * @throws Throwable Whatever code hooked on the order or the event threw.
	 */
	private static function attempt( $row, Send4WC_Api_Client $client, $failure ) {
		$event = Send4WC_Order_Payload::build( Send4WC_Queue::envelope( $row ) );

		if ( is_wp_error( $event ) ) {
			return $event;
		}

		// A credential that can never work is the same answer for every row,
		// and it is already known: no request needed to learn it.
		return $failure instanceof Send4WC_Api_Result ? $failure : $client->send_store_event( $event );
	}

	/**
	 * Record a row whose event threw while it was built or sent.
	 *
	 * Only the error's class and where it was thrown are kept. Its message is
	 * somebody else's wording and may quote the order.
	 *
	 * @param object    $row   Queue row.
	 * @phpstan-param Send4WCQueueRow $row
	 * @param Throwable $error What was thrown.
	 * @return void
	 */
	private static function record_thrown( $row, Throwable $error ): void {
		$message = sprintf(
			/* translators: %s: the PHP error class, e.g. TypeError. */
			__( 'An error on this site stopped the order event from being sent (%s).', 'send4-for-woocommerce' ),
			get_class( $error )
		);
		$status = Send4WC_Queue::record_failure( $row, $message );
		$failed = Send4WC_Queue::STATUS_FAILED === $status;

		Send4WC_Settings::record_delivery( $failed ? 'failed' : 'queued', $message );
		Send4WC_Logger::log(
			'error',
			$failed
				? sprintf( 'Order event still failing on this site; giving up after %d attempts.', Send4WC_Queue::MAX_ATTEMPTS )
				: 'An error on this site stopped an order event; rescheduled.',
			array(
				'topic'    => $row->topic,
				'event_id' => $row->event_id,
				'attempt'  => (int) $row->attempts + 1,
				'error'    => get_class( $error ),
				'at'       => basename( $error->getFile() ) . ':' . $error->getLine(),
				'status'   => $failed ? 'failed' : 'queued',
			)
		);
	}

	/**
	 * Move this connection's dead letters back to pending and wake the worker.
	 *
	 * Called from the dashboard and `wp send4wc requeue`, once whatever made the
	 * rows fail has been fixed.
	 *
	 * @return int Rows requeued.
	 */
	public static function requeue(): int {
		if ( ! Send4WC_Settings::has_credentials() || ! Send4WC_Queue::table_exists() ) {
			return 0;
		}

		$moved = Send4WC_Queue::requeue( Send4WC_Queue::current_client_id() );

		if ( $moved > 0 ) {
			Send4WC_Cron::ensure_scheduled();
			Send4WC_Logger::log( 'info', 'Failed order events put back on the queue for another attempt.', array( 'count' => $moved ) );
		}

		return $moved;
	}

	/**
	 * What a final answer means for the dashboard.
	 *
	 * @param Send4WC_Api_Result $result A final result.
	 * @return string delivered, duplicate or unrouted.
	 */
	private static function final_status( Send4WC_Api_Result $result ): string {
		if ( Send4WC_Api_Result::DUPLICATE === $result->outcome ) {
			return 'duplicate';
		}

		return Send4WC_Api_Result::UNROUTED === $result->outcome ? 'unrouted' : 'delivered';
	}

	/**
	 * Drop the every-minute event once there is nothing left for it to do.
	 *
	 * An idle site should not wake WP-Cron sixty times an hour. Enqueueing and
	 * requeueing schedule it again, and the daily sweep re-ensures it as a
	 * safety net.
	 *
	 * @return void
	 */
	private static function unschedule_when_idle(): void {
		if ( Send4WC_Queue::has_pending() ) {
			return;
		}

		Send4WC_Cron::unschedule();

		// An order can be queued between the look above and the unschedule. Its
		// request saw the event still scheduled, and this run's own Action
		// Scheduler action still in progress, so it scheduled nothing: without
		// a second look the row would wait for the hourly sync.
		if ( Send4WC_Queue::has_pending() ) {
			Send4WC_Cron::ensure_scheduled();
		}
	}
}
