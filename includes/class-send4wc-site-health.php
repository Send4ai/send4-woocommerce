<?php
/**
 * Send4 for WooCommerce on the Site Health screens.
 *
 * @package Send4WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Two tests under Tools → Site Health, and a section under its Info tab.
 *
 * Every order event leaves the store from a queue that WP-Cron drains. A store
 * whose WP-Cron has stopped shows nothing wrong anywhere else: the orders are
 * queued, the buyer is simply never texted. That is what the queue test is for.
 *
 * Everything is drawn from what the plugin already holds: the stored
 * connection, the last handshake while it is still cached, the minimum version
 * Send4 last asked for, and the queue table. Nothing here asks Send4 anything,
 * so opening Site Health, or WordPress running its weekly check, sends no
 * request.
 *
 * The Info section is `wp send4wc status` for a store owner with no shell: the
 * facts a support request needs. The account name and the client id are
 * marked private, which keeps them out of "Copy site info to clipboard". No
 * secret, order or buyer is shown anywhere.
 */
class Send4WC_Site_Health {

	/**
	 * How late the queue's event may be before it counts as not running.
	 *
	 * The event is due every minute. Ten minutes is far beyond a busy store's
	 * jitter, and already longer than a buyer should wait for the first text.
	 */
	const OVERDUE_SECONDS = 600;

	/**
	 * Register the hooks.
	 *
	 * @return void
	 */
	public static function boot(): void {
		add_filter( 'site_status_tests', array( __CLASS__, 'register_tests' ) );
		add_filter( 'debug_information', array( __CLASS__, 'debug_information' ) );
	}

	/**
	 * Add the two tests.
	 *
	 * Direct tests, as neither waits on the network.
	 *
	 * @param mixed $tests Site Health tests, by kind.
	 * @return mixed
	 */
	public static function register_tests( $tests ) {
		if ( ! is_array( $tests ) || ( isset( $tests['direct'] ) && ! is_array( $tests['direct'] ) ) ) {
			return $tests;
		}

		$tests['direct']['send4wc_connection'] = array(
			'label' => __( 'Send4 for WooCommerce connection', 'send4-for-woocommerce' ),
			'test'  => array( __CLASS__, 'test_connection' ),
		);

		$tests['direct']['send4wc_queue'] = array(
			'label' => __( 'Send4 for WooCommerce order events', 'send4-for-woocommerce' ),
			'test'  => array( __CLASS__, 'test_queue' ),
		);

		return $tests;
	}

	/**
	 * Is the store connected, and is anything known to be wrong with that?
	 *
	 * A failed handshake is only cached for a minute, so "refused" and
	 * "unreachable" show here just after the Send4 screen found them. What
	 * always shows is a plugin that is active and connected to nothing, and a
	 * plugin older than Send4 asks for.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_connection(): array {
		$state      = Send4WC_Connection::connection_state( Send4WC_Connection::cached_handshake() );
		$connection = Send4WC_Settings::connection();
		$screen     = self::screen_url();

		if ( 'disconnected' === $state ) {
			return self::result(
				'send4wc_connection',
				'recommended',
				__( 'Send4 for WooCommerce is not connected', 'send4-for-woocommerce' ),
				__( 'Send4 for WooCommerce is active but not connected to a Send4 account, so no order is sent to Send4 and no buyer is texted.', 'send4-for-woocommerce' ),
				$screen,
				__( 'Connect to Send4', 'send4-for-woocommerce' )
			);
		}

		if ( 'rejected' === $state ) {
			return self::result(
				'send4wc_connection',
				'critical',
				__( 'Send4 refused this store\'s connection', 'send4-for-woocommerce' ),
				Send4WC_Connection::outage_message( $state ),
				$screen,
				__( 'Open the Send4 screen', 'send4-for-woocommerce' )
			);
		}

		if ( 'unreachable' === $state ) {
			return self::result(
				'send4wc_connection',
				'recommended',
				__( 'Send4 could not be reached', 'send4-for-woocommerce' ),
				Send4WC_Connection::outage_message( $state ),
				$screen,
				__( 'Open the Send4 screen', 'send4-for-woocommerce' )
			);
		}

		$minimum = Send4WC_Minimum_Version::unmet();

		if ( null !== $minimum ) {
			$stored = Send4WC_Minimum_Version::stored();

			return self::result(
				'send4wc_connection',
				'recommended',
				__( 'Send4 asks for a newer version of Send4 for WooCommerce', 'send4-for-woocommerce' ),
				null !== $stored && '' !== $stored['message']
					? $stored['message']
					: sprintf(
						/* translators: %s: the minimum plugin version Send4 asks for, e.g. 0.3.0. */
						__( 'Send4 needs version %s or newer of this plugin. Update it from Dashboard → Updates. Your order events keep sending in the meantime.', 'send4-for-woocommerce' ),
						$minimum
					),
				is_multisite() ? network_admin_url( 'update-core.php' ) : admin_url( 'update-core.php' ),
				__( 'Go to Updates', 'send4-for-woocommerce' )
			);
		}

		$description = '' !== $connection['client_name']
			? sprintf(
				/* translators: %s: the name of the Send4 account. */
				__( 'This store is connected to the Send4 account %s.', 'send4-for-woocommerce' ),
				$connection['client_name']
			)
			: __( 'This store is connected to a Send4 account.', 'send4-for-woocommerce' );

		// Said plainly, because "connected" here means "holds credentials":
		// this screen never asks Send4 whether they still work.
		$description .= ' ' . __( 'Site Health does not contact Send4. To check that Send4 answers, press Test connection on the Send4 screen.', 'send4-for-woocommerce' );

		return self::result(
			'send4wc_connection',
			'good',
			__( 'Send4 for WooCommerce is connected', 'send4-for-woocommerce' ),
			$description,
			$screen,
			__( 'Open the Send4 screen', 'send4-for-woocommerce' )
		);
	}

	/**
	 * Is anything stuck between this store and Send4?
	 *
	 * In order of how much is at stake: no table to hold an order event in,
	 * events waiting with nothing running to send them, events that were never
	 * delivered, events on their way.
	 *
	 * @return array<string,mixed>
	 */
	public static function test_queue(): array {
		$screen = self::screen_url();

		if ( ! Send4WC_Queue::table_exists() ) {
			return self::result(
				'send4wc_queue',
				'critical',
				__( 'The Send4 for WooCommerce queue table is missing', 'send4-for-woocommerce' ),
				__( 'Every order event waits in this table until Send4 has it. Without the table no order reaches Send4 and no buyer is texted. Deactivate Send4 for WooCommerce and activate it again to create the table; your connection is kept.', 'send4-for-woocommerce' ),
				admin_url( 'plugins.php' ),
				__( 'Go to Plugins', 'send4-for-woocommerce' )
			);
		}

		$counts  = Send4WC_Queue::counts();
		$pending = $counts[ Send4WC_Queue::STATUS_PENDING ];
		$failed  = $counts[ Send4WC_Queue::STATUS_FAILED ] + $counts[ Send4WC_Queue::STATUS_PERMANENT ];

		if ( $pending > 0 && self::queue_is_stalled() ) {
			return self::result(
				'send4wc_queue',
				'critical',
				__( 'Order events are waiting and nothing is sending them', 'send4-for-woocommerce' ),
				sprintf(
					/* translators: %s: a number of order events. */
					_n(
						'%s order event is waiting to be sent to Send4, and the scheduled task that sends it is not running, so its buyer has not been texted. This usually means WP-Cron is disabled on this site, or nothing is triggering it.',
						'%s order events are waiting to be sent to Send4, and the scheduled task that sends them is not running, so their buyers have not been texted. This usually means WP-Cron is disabled on this site, or nothing is triggering it.',
						$pending,
						'send4-for-woocommerce'
					),
					number_format_i18n( $pending )
				),
				$screen,
				__( 'Open the Send4 screen', 'send4-for-woocommerce' )
			);
		}

		if ( $failed > 0 ) {
			return self::result(
				'send4wc_queue',
				'recommended',
				__( 'Some order events were not delivered to Send4', 'send4-for-woocommerce' ),
				sprintf(
					/* translators: %s: a number of order events. */
					_n(
						'%s order event was not delivered: Send4 refused it, or could not be reached for about a day and a half. The Send4 screen lists it with the reason, and can put it back on the queue.',
						'%s order events were not delivered: Send4 refused them, or could not be reached for about a day and a half. The Send4 screen lists them with the reason, and can put them back on the queue.',
						$failed,
						'send4-for-woocommerce'
					),
					number_format_i18n( $failed )
				),
				$screen,
				__( 'Open the Send4 screen', 'send4-for-woocommerce' )
			);
		}

		if ( $pending > 0 ) {
			return self::result(
				'send4wc_queue',
				'good',
				__( 'Order events are on their way to Send4', 'send4-for-woocommerce' ),
				sprintf(
					/* translators: %s: a number of order events. */
					_n(
						'%s order event is waiting to be sent, or is being retried because Send4 could not take it straight away.',
						'%s order events are waiting to be sent, or are being retried because Send4 could not take them straight away.',
						$pending,
						'send4-for-woocommerce'
					),
					number_format_i18n( $pending )
				),
				$screen,
				__( 'Open the Send4 screen', 'send4-for-woocommerce' )
			);
		}

		return self::result(
			'send4wc_queue',
			'good',
			__( 'No order event is waiting to be sent to Send4', 'send4-for-woocommerce' ),
			__( 'An order event waits in a queue on this site until Send4 has it, usually less than a minute, and is retried for about a day and a half when Send4 cannot be reached. The queue is empty.', 'send4-for-woocommerce' )
		);
	}

	/**
	 * The Send4 address with no username or password in it.
	 *
	 * The Info section is made to be copied into a support request, and an
	 * address behind a proxy can carry both.
	 *
	 * @param string $url The configured address.
	 * @return string
	 */
	private static function address_without_credentials( $url ): string {
		$url   = (string) $url;
		$parts = wp_parse_url( $url );

		if ( ! is_array( $parts ) || empty( $parts['host'] ) || ( ! isset( $parts['user'] ) && ! isset( $parts['pass'] ) ) ) {
			return $url;
		}

		return ( isset( $parts['scheme'] ) ? $parts['scheme'] . '://' : '' )
			. $parts['host']
			. ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' )
			. ( isset( $parts['path'] ) ? $parts['path'] : '' );
	}

	/**
	 * Add the Send4 for WooCommerce section to Site Health → Info.
	 *
	 * @param mixed $info Debug information, by section.
	 * @return mixed
	 */
	public static function debug_information( $info ) {
		if ( ! is_array( $info ) ) {
			return $info;
		}

		$connection = Send4WC_Settings::connection();
		$state      = Send4WC_Connection::connection_state( Send4WC_Connection::cached_handshake() );
		$has_table  = Send4WC_Queue::table_exists();
		$counts     = $has_table ? Send4WC_Queue::counts() : array();
		$next       = wp_next_scheduled( Send4WC_Cron::HOOK );
		$minimum    = Send4WC_Minimum_Version::stored();
		$topics     = Send4WC_Settings::store_topics();
		$sync       = Send4WC_Settings::store_sync();
		$starts     = self::statuses( $topics['start_topics'] );
		$ends       = self::statuses( array_diff( $topics['lifecycle_topics'], $topics['start_topics'] ) );

		$fields = array(
			'version'         => array(
				'label' => __( 'Plugin version', 'send4-for-woocommerce' ),
				'value' => SEND4WC_VERSION,
			),
			'connection'      => array(
				'label' => __( 'Connection', 'send4-for-woocommerce' ),
				'value' => self::state_label( $state ),
				'debug' => $state,
			),
			'account'         => array(
				'label'   => __( 'Account', 'send4-for-woocommerce' ),
				'value'   => '' !== $connection['client_name'] ? $connection['client_name'] : __( 'None', 'send4-for-woocommerce' ),
				'private' => true,
			),
			'client_id'       => array(
				'label'   => __( 'Client ID', 'send4-for-woocommerce' ),
				'value'   => '' !== $connection['client_id'] ? $connection['client_id'] : __( 'None', 'send4-for-woocommerce' ),
				'private' => true,
			),
			'api_url'         => array(
				'label' => __( 'Send4 URL', 'send4-for-woocommerce' ),
				'value' => self::address_without_credentials( Send4WC_Settings::base_url() ),
			),
			'minimum_version' => array(
				'label' => __( 'Plugin version Send4 asks for', 'send4-for-woocommerce' ),
				'value' => null !== $minimum && '' !== $minimum['minimum_version'] ? $minimum['minimum_version'] : __( 'None', 'send4-for-woocommerce' ),
				'debug' => null !== $minimum && '' !== $minimum['minimum_version'] ? $minimum['minimum_version'] : 'none',
			),
			'start_statuses'  => array(
				'label' => __( 'Order statuses that start a flow', 'send4-for-woocommerce' ),
				'value' => '' !== $starts ? $starts : __( 'None, so no order is sent', 'send4-for-woocommerce' ),
				'debug' => '' !== $starts ? $starts : 'none',
			),
			'end_statuses'    => array(
				'label' => __( 'Order statuses that only end a conversation', 'send4-for-woocommerce' ),
				'value' => '' !== $ends ? $ends : __( 'None', 'send4-for-woocommerce' ),
				'debug' => '' !== $ends ? $ends : 'none',
			),
			'store_sync'      => array(
				'label' => __( 'Statuses and categories last sent to Send4', 'send4-for-woocommerce' ),
				'value' => '' !== $sync['at'] ? $sync['at'] . ' UTC' : __( 'Never', 'send4-for-woocommerce' ),
				'debug' => '' !== $sync['at'] ? $sync['at'] . ' UTC' : 'never',
			),
			'queue_table'     => array(
				'label' => __( 'Queue table', 'send4-for-woocommerce' ),
				'value' => $has_table ? Send4WC_Queue::table() : __( 'Missing', 'send4-for-woocommerce' ),
				'debug' => $has_table ? Send4WC_Queue::table() : 'missing',
			),
		);

		// One line, not three: WordPress prints a bare 0 as "undefined" in the
		// text "Copy site info to clipboard" produces, and an empty queue is the
		// usual case. The debug text uses the names `wp send4wc queue` prints.
		if ( $has_table ) {
			$fields['queue'] = array(
				'label' => __( 'Order events', 'send4-for-woocommerce' ),
				'value' => sprintf(
					/* translators: 1: order events waiting to be sent. 2: order events that ran out of retries. 3: order events that could not be sent or were refused. */
					__( 'Waiting to send: %1$s. Ran out of retries: %2$s. Not sent, or refused by Send4: %3$s.', 'send4-for-woocommerce' ),
					number_format_i18n( $counts[ Send4WC_Queue::STATUS_PENDING ] ),
					number_format_i18n( $counts[ Send4WC_Queue::STATUS_FAILED ] ),
					number_format_i18n( $counts[ Send4WC_Queue::STATUS_PERMANENT ] )
				),
				'debug' => sprintf(
					'%s %d, %s %d, %s %d',
					Send4WC_Queue::STATUS_PENDING,
					$counts[ Send4WC_Queue::STATUS_PENDING ],
					Send4WC_Queue::STATUS_FAILED,
					$counts[ Send4WC_Queue::STATUS_FAILED ],
					Send4WC_Queue::STATUS_PERMANENT,
					$counts[ Send4WC_Queue::STATUS_PERMANENT ]
				),
			);
		}

		$fields['next_run'] = array(
			'label' => __( 'Next queue run', 'send4-for-woocommerce' ),
			'value' => $next ? gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : __( 'Not scheduled', 'send4-for-woocommerce' ),
			'debug' => $next ? gmdate( 'Y-m-d H:i:s', $next ) . ' UTC' : 'not scheduled',
		);

		$info['send4wc'] = array(
			'label'  => __( 'Send4 for WooCommerce', 'send4-for-woocommerce' ),
			'fields' => $fields,
		);

		return $info;
	}

	/**
	 * Topics as a list of status slugs, the way WooCommerce names them.
	 *
	 * @param string[] $topics `order.status.<status>` topics.
	 * @return string
	 */
	private static function statuses( array $topics ): string {
		$statuses = array();

		foreach ( $topics as $topic ) {
			$statuses[] = substr( $topic, strlen( Send4WC_Order_Payload::TOPIC_PREFIX ) );
		}

		return implode( ', ', $statuses );
	}

	/**
	 * Are rows waiting with nothing about to send them?
	 *
	 * True when the queue's event is not scheduled at all, or was due long
	 * enough ago that WP-Cron is evidently not firing. Only meaningful while
	 * something is pending: an empty queue schedules nothing.
	 *
	 * @return bool
	 */
	private static function queue_is_stalled(): bool {
		$next = wp_next_scheduled( Send4WC_Cron::HOOK );

		return false === $next || ( time() - (int) $next ) > self::OVERDUE_SECONDS;
	}

	/**
	 * A connection_state() value in words.
	 *
	 * @param string $state A Send4WC_Connection::connection_state() value.
	 * @return string
	 */
	private static function state_label( string $state ): string {
		switch ( $state ) {
			case 'disconnected':
				return __( 'Not connected', 'send4-for-woocommerce' );
			case 'connected':
				return __( 'Connected', 'send4-for-woocommerce' );
			case 'unreachable':
				return __( 'Send4 could not be reached', 'send4-for-woocommerce' );
			case 'rejected':
				return __( 'Send4 refused the connection', 'send4-for-woocommerce' );
			default:
				return __( 'Connected, not checked in the last few minutes', 'send4-for-woocommerce' );
		}
	}

	/**
	 * The plugin's screen, under WooCommerce.
	 *
	 * @return string
	 */
	private static function screen_url(): string {
		return add_query_arg( 'page', Send4WC_Admin::PAGE_SLUG, admin_url( 'admin.php' ) );
	}

	/**
	 * A test result in the shape Site Health draws.
	 *
	 * Description and action are HTML there, so both are escaped here: the
	 * description can be Send4's own message from the network.
	 *
	 * @param string $test         Test identifier.
	 * @param string $status       good, recommended or critical.
	 * @param string $label        Headline.
	 * @param string $description  One paragraph, plain text.
	 * @param string $action_url   Where the action leads, or '' for none.
	 * @param string $action_label The action's link text.
	 * @return array<string,mixed>
	 */
	private static function result( string $test, string $status, string $label, string $description, string $action_url = '', string $action_label = '' ): array {
		return array(
			'label'       => $label,
			'status'      => $status,
			'badge'       => array(
				'label' => __( 'Send4', 'send4-for-woocommerce' ),
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( $description ) . '</p>',
			'actions'     => '' !== $action_url
				? '<p><a href="' . esc_url( $action_url ) . '">' . esc_html( $action_label ) . '</a></p>'
				: '',
			'test'        => $test,
		);
	}
}
