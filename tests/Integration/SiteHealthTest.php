<?php
/**
 * What Tools → Site Health says about Send4 for WooCommerce.
 *
 * @package Send4WC
 */

/**
 * Site Health is where a store owner looks when something is quietly wrong,
 * and where a support request starts. These tests pin down the things that
 * make it worth having there: it reports what is actually stored, in the order
 * of how much is at stake, it notices a queue that nothing is draining, and it
 * does all of it without asking Send4 anything or showing a secret.
 */
class Send4WC_Site_Health_Test extends Send4WC_Test_Case {

	/**
	 * Start every test with nothing scheduled, so each one says what is.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		wp_clear_scheduled_hook( Send4WC_Cron::HOOK );
	}

	/**
	 * A queue row, without the event and the action a real one schedules.
	 *
	 * @param int    $order_id Order id; makes the event id unique.
	 * @param string $status   Queue status.
	 * @return void
	 */
	private function seed( $order_id, $status = Send4WC_Queue::STATUS_PENDING ) {
		global $wpdb;

		$event_id = 'woo:' . $order_id . ':order.status.processing';

		$this->assertIsInt(
			Send4WC_Queue::enqueue(
				array(
					'event' => array(
						'id'          => $event_id,
						'topic'       => 'order.status.processing',
						'occurred_at' => '2026-11-10T09:00:00+00:00',
					),
					'order' => array( 'id' => (string) $order_id ),
					'full'  => true,
				),
				'order.status.processing'
			)
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->update(
			Send4WC_Queue::table(),
			array(
				'status'     => $status,
				'last_error' => 'Send4 returned status 500.',
			),
			array( 'event_id' => $event_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		wp_clear_scheduled_hook( Send4WC_Cron::HOOK );
	}

	/**
	 * Cache a failed handshake the way the Send4 screen would have.
	 *
	 * @param string $code   Error code.
	 * @param int    $status HTTP status, or 0 for none.
	 * @return void
	 */
	private function cacheFailure( $code, $status = 0 ) {
		set_transient(
			Send4WC_Connection::HANDSHAKE_CACHE,
			array(
				Send4WC_Connection::HANDSHAKE_FAILURE_KEY => array(
					'code'    => $code,
					'message' => 'It failed.',
					'data'    => $status ? array( 'status' => $status ) : '',
				),
			),
			60
		);
	}

	/**
	 * Both tests are direct tests, next to whatever was there.
	 *
	 * @return void
	 */
	public function test_both_tests_are_registered_through_the_filter() {
		$tests = apply_filters(
			'site_status_tests',
			array(
				'direct' => array( 'someone_elses' => array( 'label' => 'Theirs' ) ),
				'async'  => array(),
			)
		);

		$this->assertArrayHasKey( 'someone_elses', $tests['direct'] );
		$this->assertSame( array(), $tests['async'] );

		foreach ( array( 'send4wc_connection', 'send4wc_queue' ) as $test ) {
			$this->assertArrayHasKey( $test, $tests['direct'] );
			$this->assertIsCallable( $tests['direct'][ $test ]['test'] );
			$this->assertNotSame( '', $tests['direct'][ $test ]['label'] );
		}
	}

	/**
	 * Another plugin can leave the filter holding anything; that is not ours to
	 * repair, and not a reason to raise a warning on the Site Health screen.
	 *
	 * @return void
	 */
	public function test_a_filter_value_that_is_not_a_list_of_tests_is_left_alone() {
		$this->assertSame( 'broken', Send4WC_Site_Health::register_tests( 'broken' ) );
		$this->assertSame( array( 'direct' => 'broken' ), Send4WC_Site_Health::register_tests( array( 'direct' => 'broken' ) ) );
		$this->assertNull( Send4WC_Site_Health::debug_information( null ) );
	}

	/**
	 * An active plugin connected to nothing sends nothing, and says so.
	 *
	 * @return void
	 */
	public function test_a_store_with_no_connection_is_told_so() {
		Send4WC_Settings::disconnect();

		$result = Send4WC_Site_Health::test_connection();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( 'send4wc_connection', $result['test'] );
		$this->assertStringContainsString( 'page=' . Send4WC_Admin::PAGE_SLUG, $result['actions'] );
	}

	/**
	 * A connected store is good, names the account, and admits what it has not
	 * checked.
	 *
	 * @return void
	 */
	public function test_a_connected_store_is_good_and_names_the_account() {
		$result = Send4WC_Site_Health::test_connection();

		$this->assertSame( 'good', $result['status'] );
		$this->assertStringContainsString( 'Baldai UAB', $result['description'] );
		$this->assertStringContainsString( 'does not contact Send4', $result['description'] );
	}

	/**
	 * While a refused connection is known, it is the one critical state:
	 * order events are refused too, not retried.
	 *
	 * @return void
	 */
	public function test_a_refused_connection_is_critical() {
		$this->cacheFailure( 'send4wc_token_rejected', 401 );

		$result = Send4WC_Site_Health::test_connection();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( 'Order events are not being delivered until it is fixed', $result['description'] );
	}

	/**
	 * An outage queues order events, so it is a recommendation, not an alarm.
	 *
	 * @return void
	 */
	public function test_an_unreachable_send4_is_a_recommendation() {
		$this->cacheFailure( 'http_request_failed' );

		$result = Send4WC_Site_Health::test_connection();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'Order events are being queued', $result['description'] );
	}

	/**
	 * The minimum version Send4 asked for outlives the handshake cache, so
	 * this shows a week later too. Orders keep sending: a recommendation.
	 *
	 * @return void
	 */
	public function test_a_plugin_older_than_send4_asks_for_is_a_recommendation() {
		update_option(
			Send4WC_Minimum_Version::OPTION,
			array(
				'minimum_version' => '99.0.0',
				'message'         => '',
				'checked_at'      => time(),
			)
		);

		$result = Send4WC_Site_Health::test_connection();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '99.0.0', $result['description'] );
		$this->assertStringContainsString( 'update-core.php', $result['actions'] );
	}

	/**
	 * Send4 may word the request itself. That text came over the network and
	 * is drawn as HTML here, so it is escaped whatever it holds.
	 *
	 * @return void
	 */
	public function test_send4s_own_message_is_escaped() {
		update_option(
			Send4WC_Minimum_Version::OPTION,
			array(
				'minimum_version' => '99.0.0',
				'message'         => '<script>alert(1)</script>Update to 99.',
				'checked_at'      => time(),
			)
		);

		$result = Send4WC_Site_Health::test_connection();

		$this->assertStringNotContainsString( '<script>', $result['description'] );
		$this->assertStringContainsString( 'Update to 99.', $result['description'] );
	}

	/**
	 * Nothing queued is the ordinary state.
	 *
	 * @return void
	 */
	public function test_an_empty_queue_is_good() {
		$result = Send4WC_Site_Health::test_queue();

		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( 'send4wc_queue', $result['test'] );
		$this->assertSame( '', $result['actions'] );
	}

	/**
	 * An order event on its way, with the queue's event scheduled, needs
	 * nobody's attention.
	 *
	 * @return void
	 */
	public function test_an_event_waiting_on_schedule_is_good() {
		$this->seed( 9001 );
		wp_schedule_event( time() + 30, 'hourly', Send4WC_Cron::HOOK );

		$result = Send4WC_Site_Health::test_queue();

		$this->assertSame( 'good', $result['status'] );
		$this->assertStringContainsString( '1 order event ', $result['description'] );
	}

	/**
	 * The queue as the plugin itself leaves it after an order: a row, and the
	 * every-minute event beside it.
	 *
	 * @return void
	 */
	public function test_an_order_just_queued_is_good() {
		$this->queueEvent( $this->makeOrder() );

		$this->assertNotFalse( wp_next_scheduled( Send4WC_Cron::HOOK ) );
		$this->assertSame( 'good', Send4WC_Site_Health::test_queue()['status'] );
	}

	/**
	 * An order event waiting with nothing scheduled will wait for ever, and
	 * its buyer with it.
	 *
	 * @return void
	 */
	public function test_a_waiting_event_with_nothing_scheduled_is_critical() {
		$this->seed( 9001 );
		$this->seed( 9002 );

		$result = Send4WC_Site_Health::test_queue();

		$this->assertSame( 'critical', $result['status'] );
		$this->assertStringContainsString( '2 order events ', $result['description'] );
		$this->assertStringContainsString( 'WP-Cron', $result['description'] );
	}

	/**
	 * Scheduled is not the same as running: an event due every minute that is
	 * twenty minutes late means WP-Cron is not firing.
	 *
	 * @return void
	 */
	public function test_a_waiting_event_whose_run_is_long_overdue_is_critical() {
		$this->seed( 9001 );
		wp_schedule_event( time() - 20 * MINUTE_IN_SECONDS, 'hourly', Send4WC_Cron::HOOK );

		$this->assertSame( 'critical', Send4WC_Site_Health::test_queue()['status'] );
	}

	/**
	 * An overdue event with an empty queue is nobody's problem: the queue's
	 * event has nothing to do.
	 *
	 * @return void
	 */
	public function test_an_overdue_event_with_nothing_waiting_is_still_good() {
		wp_schedule_event( time() - 20 * MINUTE_IN_SECONDS, 'hourly', Send4WC_Cron::HOOK );

		$this->assertSame( 'good', Send4WC_Site_Health::test_queue()['status'] );
	}

	/**
	 * Order events that were never delivered are counted, and the Send4 screen
	 * is where they can be sent again.
	 *
	 * @return void
	 */
	public function test_events_that_were_never_delivered_are_a_recommendation() {
		$this->seed( 9001, Send4WC_Queue::STATUS_FAILED );
		$this->seed( 9002, Send4WC_Queue::STATUS_FAILED );
		$this->seed( 9003, Send4WC_Queue::STATUS_PERMANENT );

		$result = Send4WC_Site_Health::test_queue();

		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '3 order events were not delivered', $result['description'] );
		$this->assertStringContainsString( 'page=' . Send4WC_Admin::PAGE_SLUG, $result['actions'] );
	}

	/**
	 * A stalled queue outranks old failures: the failures are already lost,
	 * the waiting orders are being lost now.
	 *
	 * @return void
	 */
	public function test_a_stalled_queue_is_reported_before_old_failures() {
		$this->seed( 9001, Send4WC_Queue::STATUS_FAILED );
		$this->seed( 9002 );

		$this->assertSame( 'critical', Send4WC_Site_Health::test_queue()['status'] );
	}

	/**
	 * Without the table no order event has anywhere to wait, so none is sent.
	 *
	 * @return void
	 */
	public function test_a_missing_queue_table_is_critical() {
		// The suite turns every CREATE and DROP into a TEMPORARY one, which
		// SHOW TABLES does not list: the real table has to go for this.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		Send4WC_Queue::drop();

		try {
			$this->assertFalse( Send4WC_Queue::table_exists() );

			$result = Send4WC_Site_Health::test_queue();
			$info   = Send4WC_Site_Health::debug_information( array() );

			$this->assertSame( 'critical', $result['status'] );
			$this->assertSame( 'missing', $info['send4wc']['fields']['queue_table']['debug'] );
			$this->assertArrayNotHasKey( 'queue', $info['send4wc']['fields'] );
		} finally {
			Send4WC_Queue::install();
		}

		$this->assertTrue( Send4WC_Queue::table_exists() );
	}

	/**
	 * The Info tab carries what `wp send4wc status` prints.
	 *
	 * @return void
	 */
	public function test_the_info_section_reports_the_stored_state() {
		$this->wantTopics( array( 'order.status.processing', 'order.status.ready-to-ship' ), array( 'order.status.processing', 'order.status.cancelled' ) );
		$this->seed( 9001 );
		$this->seed( 9002, Send4WC_Queue::STATUS_PERMANENT );

		$info = Send4WC_Site_Health::debug_information( array( 'wp-core' => array( 'label' => 'WordPress' ) ) );

		$this->assertArrayHasKey( 'wp-core', $info, 'The other sections are kept.' );

		$fields = $info['send4wc']['fields'];

		$this->assertSame( SEND4WC_VERSION, $fields['version']['value'] );
		$this->assertSame( 'unchecked', $fields['connection']['debug'] );
		$this->assertSame( 'Baldai UAB', $fields['account']['value'] );
		$this->assertSame( 'test-client-id', $fields['client_id']['value'] );
		$this->assertSame( Send4WC_Settings::base_url(), $fields['api_url']['value'] );
		$this->assertSame( 'none', $fields['minimum_version']['debug'] );
		$this->assertSame( 'processing, ready-to-ship', $fields['start_statuses']['debug'] );
		$this->assertSame( 'cancelled', $fields['end_statuses']['debug'], 'A status that also starts a flow is listed once, as a start.' );
		$this->assertSame( 'never', $fields['store_sync']['debug'] );
		$this->assertSame( Send4WC_Queue::table(), $fields['queue_table']['value'] );
		$this->assertSame( 'pending 1, failed 0, failed_permanent 1', $fields['queue']['debug'] );
		$this->assertSame( 'not scheduled', $fields['next_run']['debug'] );
	}

	/**
	 * A store Send4 wants nothing from sends nothing, which is the first thing
	 * a support request needs to know.
	 *
	 * @return void
	 */
	public function test_the_info_section_says_when_no_status_starts_a_flow() {
		$this->wantTopics( array(), array() );

		$fields = Send4WC_Site_Health::debug_information( array() )['send4wc']['fields'];

		$this->assertSame( 'none', $fields['start_statuses']['debug'] );
		$this->assertSame( 'None, so no order is sent', $fields['start_statuses']['value'] );
		$this->assertSame( 'none', $fields['end_statuses']['debug'] );
	}

	/**
	 * "Copy site info to clipboard" is pasted into forums and tickets. What
	 * identifies the account stays out of it, and the secret is nowhere at all.
	 *
	 * @return void
	 */
	public function test_the_info_section_keeps_the_account_private_and_never_shows_the_secret() {
		$info   = Send4WC_Site_Health::debug_information( array() );
		$fields = $info['send4wc']['fields'];

		$this->assertTrue( $fields['account']['private'] );
		$this->assertTrue( $fields['client_id']['private'] );

		$everything = (string) wp_json_encode( $info ) . wp_json_encode( Send4WC_Site_Health::test_connection() ) . wp_json_encode( Send4WC_Site_Health::test_queue() );

		$this->assertStringNotContainsString( 'test-client-secret', $everything );
	}

	/**
	 * What "Copy site info to clipboard" actually produces, through WordPress's
	 * own formatter rather than by reading the fields back.
	 *
	 * It prints any value that is empty() as "undefined", a bare 0 included,
	 * which is how an empty queue would read as three unknowns.
	 *
	 * @return void
	 */
	public function test_the_copied_text_has_no_undefined_value_and_no_private_one() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-debug-data.php';

		$copied = WP_Debug_Data::format( Send4WC_Site_Health::debug_information( array() ), 'debug' );

		$this->assertStringContainsString( 'queue: pending 0, failed 0, failed_permanent 0', $copied );
		$this->assertStringContainsString( 'connection: unchecked', $copied );
		$this->assertStringNotContainsString( 'undefined', $copied );
		$this->assertStringNotContainsString( 'Baldai UAB', $copied );
		$this->assertStringNotContainsString( 'test-client-id', $copied );
	}

	/**
	 * Opening Site Health, or WordPress running its weekly check, must not be
	 * a reason for a request to Send4: the readme lists every one the plugin
	 * makes, and this is not among them.
	 *
	 * @return void
	 */
	public function test_nothing_here_asks_send4_anything() {
		$this->seed( 9001 );

		Send4WC_Site_Health::test_connection();
		Send4WC_Site_Health::test_queue();
		Send4WC_Site_Health::debug_information( array() );

		$this->assertSame( 0, $this->http->requestCount() );
	}

	/**
	 * The Info section is made to be copied into a support request, and an
	 * address behind a proxy can carry a username and a password.
	 *
	 * @return void
	 */
	public function test_the_send4_address_is_shown_without_credentials() {
		update_option( Send4WC_Settings::BASE_URL_OPTION, 'https://proxy-user:proxy-secret@staging.send4.ai:8443/base' );

		$info  = Send4WC_Site_Health::debug_information( array() );
		$value = $info['send4wc']['fields']['api_url']['value'];

		$this->assertSame( 'https://staging.send4.ai:8443/base', $value );
		$this->assertStringNotContainsString( 'proxy-secret', (string) wp_json_encode( $info ) );
	}
}
