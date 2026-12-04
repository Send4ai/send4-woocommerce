<?php
/**
 * The store's connection to Send4, as every part of the plugin sees it.
 *
 * @package Send4WC
 */

defined( 'ABSPATH' ) || exit;

/**
 * Whether the store is connected, what the last handshake said, and the one
 * way a pair of credentials is put in place.
 *
 * All of it lived in Send4WC_Admin, the wp-admin screen's controller, which
 * the plugin only builds inside wp-admin. WP-CLI, the Site Health tests and
 * the screen's data needed it as well, and reached into that class for it. It
 * is state, not a screen, so it has a class of its own and the controller is
 * left with the page and its form handlers.
 */
class Send4WC_Connection {

	/**
	 * The transient the last handshake result is cached in, and for how long
	 * when it succeeded.
	 */
	const HANDSHAKE_CACHE   = 'send4wc_handshake';
	const HANDSHAKE_CACHE_S = 300;

	/**
	 * How long a failed handshake is remembered.
	 *
	 * Much shorter than a success, so a recovered API shows up within a minute,
	 * but long enough that clicking between screens during an outage does not
	 * wait on the network once per click.
	 */
	const HANDSHAKE_FAILURE_S = 60;

	/**
	 * The key a remembered failure is stored under inside the handshake cache.
	 * No handshake answer carries it, so the two cannot be mistaken for each
	 * other.
	 */
	const HANDSHAKE_FAILURE_KEY = 'send4wc_failure';

	/**
	 * Handshake result, cached briefly so opening a screen is cheap.
	 *
	 * Failures are cached too, for less time. Without that, every screen asked
	 * again during an outage and waited out the timeout before it could draw —
	 * and a page drawn from the cache is only fast if the cache ever holds
	 * something.
	 *
	 * An unforced call is a screen being drawn, so it waits less than an
	 * explicit Test connection does.
	 *
	 * @param bool $force Bypass the cache.
	 * @return array|WP_Error
	 */
	public static function handshake( $force = false ) {
		if ( ! $force ) {
			$cached = self::cached_handshake();

			if ( null !== $cached ) {
				return $cached;
			}
		}

		$client = new Send4WC_Api_Client( $force ? Send4WC_Api_Client::TIMEOUT_INTERACTIVE : Send4WC_Api_Client::TIMEOUT_SCREEN );
		$result = $client->handshake();

		self::remember_handshake( $result );

		return $result;
	}

	/**
	 * The last handshake result, if one is still fresh, without asking again.
	 *
	 * @return array|WP_Error|null Null when nothing is cached.
	 */
	public static function cached_handshake() {
		$cached = get_transient( self::HANDSHAKE_CACHE );

		if ( ! is_array( $cached ) ) {
			return null;
		}

		if ( ! isset( $cached[ self::HANDSHAKE_FAILURE_KEY ] ) ) {
			return $cached;
		}

		$failure = $cached[ self::HANDSHAKE_FAILURE_KEY ];

		if ( ! is_array( $failure ) || empty( $failure['code'] ) ) {
			return null;
		}

		return new WP_Error(
			(string) $failure['code'],
			isset( $failure['message'] ) ? (string) $failure['message'] : '',
			isset( $failure['data'] ) ? $failure['data'] : ''
		);
	}

	/**
	 * Keep the workspace's key from a handshake that carries one.
	 *
	 * A store connected before Send4 sent the key learns it here, on the
	 * hourly handshake. One without it changes nothing: the key is replaced
	 * only by another, or by a new connection.
	 *
	 * @param array $result A successful handshake.
	 * @return void
	 */
	private static function remember_workspace( array $result ): void {
		$key = Send4WC_Settings::workspace_key( $result['client'] ?? null );

		if ( '' === $key || ! Send4WC_Settings::has_credentials() ) {
			return;
		}

		if ( Send4WC_Settings::connection()['workspace'] !== $key ) {
			Send4WC_Settings::update_connection( array( 'workspace' => $key ) );
		}
	}

	/**
	 * Cache a handshake result for the screens.
	 *
	 * One key for both outcomes, so a failed Test connection replaces a cached
	 * success rather than leaving the screens contradicting the notice.
	 *
	 * @param array|WP_Error $result Handshake result.
	 * @return void
	 */
	private static function remember_handshake( $result ): void {
		if ( ! is_wp_error( $result ) ) {
			set_transient( self::HANDSHAKE_CACHE, $result, self::HANDSHAKE_CACHE_S );

			// Every successful handshake is the freshest word on which order
			// statuses Send4 wants, so the order hook reads it from here.
			if ( isset( $result['store'] ) && is_array( $result['store'] ) ) {
				Send4WC_Settings::update_store_topics( $result['store'] );
			}

			Send4WC_Minimum_Version::remember( $result );
			self::remember_workspace( $result );

			return;
		}

		// Stored as plain values rather than the object, which a transient
		// would have to unserialize back into a class.
		set_transient(
			self::HANDSHAKE_CACHE,
			array(
				self::HANDSHAKE_FAILURE_KEY => array(
					'code'    => $result->get_error_code(),
					'message' => $result->get_error_message(),
					'data'    => $result->get_error_data(),
				),
			),
			self::HANDSHAKE_FAILURE_S
		);
	}

	/**
	 * Which of the connection states a screen should describe.
	 *
	 * - disconnected: no credentials; nothing is sent.
	 * - unreachable:  credentials, but Send4 did not answer (or answered with
	 *                 a server error); order events are queued and retried.
	 * - rejected:     Send4 answered and refused the credentials; order events
	 *                 are refused too, not retried, so the copy has to differ.
	 * - unchecked:    credentials, and no handshake result to hand.
	 * - connected:    the handshake answered.
	 *
	 * "Rejected" mirrors what Send4WC_Api_Client treats as a permanent failure
	 * for an order event, so this screen and the delivery path agree about
	 * whether an event is waiting or lost.
	 *
	 * @param array|WP_Error|null $handshake Handshake result.
	 * @return string
	 */
	public static function connection_state( $handshake ): string {
		if ( ! Send4WC_Settings::has_credentials() ) {
			return 'disconnected';
		}

		if ( is_array( $handshake ) ) {
			return 'connected';
		}

		if ( ! is_wp_error( $handshake ) ) {
			return 'unchecked';
		}

		$code = $handshake->get_error_code();
		$data = $handshake->get_error_data();

		if ( in_array( $code, array( 'send4wc_missing_ability', 'send4wc_bad_destination', 'send4wc_not_connected' ), true ) ) {
			return 'rejected';
		}

		$status = is_array( $data ) && isset( $data['status'] ) ? (int) $data['status'] : 0;

		if ( 'send4wc_token_rejected' === $code && in_array( $status, array( 400, 401 ), true ) ) {
			return 'rejected';
		}

		return 'unreachable';
	}

	/**
	 * What a failing connection means for the store's order events, in words.
	 *
	 * @param string $state A connection_state() value.
	 * @return string Empty for states that are not failures.
	 */
	public static function outage_message( $state ) {
		if ( 'unreachable' === $state ) {
			return __( 'Send4 could not be reached just now. Order events are being queued and will be sent automatically once it answers again.', 'send4-for-woocommerce' );
		}

		if ( 'rejected' === $state ) {
			return __( 'Send4 refused this store\'s connection. Order events are not being delivered until it is fixed: test the connection again, or reconnect.', 'send4-for-woocommerce' );
		}

		return '';
	}

	/**
	 * Drop the cached handshake, whatever it says.
	 *
	 * @return void
	 */
	public static function forget_handshake(): void {
		delete_transient( self::HANDSHAKE_CACHE );
	}

	/**
	 * Prove a credential works, and only then make it this site's.
	 *
	 * The one routine behind both ways in — coming back from the Connect
	 * button, and `wp send4wc connect` — because "connected" has to mean the
	 * same thing each way: the handshake answered, so the credential is real
	 * AND carries the ability.
	 *
	 * The candidate is tried in memory first. Saving it before the handshake,
	 * as this used to, meant a mistyped secret replaced a working one, and
	 * every order event after that was refused and dead-lettered until somebody
	 * noticed. On failure nothing is written at all.
	 *
	 * That includes where the API is. `wp send4wc connect --url-base` used to
	 * save the new destination before trying the pair, so a refused pair left
	 * the site's working credentials pointed at the wrong environment. The
	 * destination is now tried and saved with the pair it belongs to.
	 *
	 * @param string $client_id     Candidate client ID.
	 * @param string $client_secret Candidate client secret.
	 * @param string $base_url      Candidate API root, '' to keep the configured one.
	 *                              The caller has checked it is an allowed address
	 *                              and that no constant pins the destination.
	 * @return array|WP_Error The handshake on success.
	 */
	public static function establish_connection( $client_id, $client_secret, $base_url = '' ) {
		$base_url = (string) $base_url;
		$result   = Send4WC_Api_Client::with_credentials( $client_id, $client_secret, Send4WC_Api_Client::TIMEOUT_INTERACTIVE, $base_url )->handshake();

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		if ( '' !== $base_url ) {
			update_option( Send4WC_Settings::BASE_URL_OPTION, untrailingslashit( $base_url ), false );
		}

		Send4WC_Settings::update_connection(
			array(
				'client_id'     => (string) $client_id,
				'client_secret' => (string) $client_secret,
				'client_name'   => isset( $result['client']['name'] ) ? (string) $result['client']['name'] : '',
				// Written even when empty: the key of the workspace this store
				// has just left must not stand for the one it joined.
				'workspace'     => Send4WC_Settings::workspace_key( $result['client'] ),
				'connected_at'  => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		// The cached token belongs to whatever credential was stored before;
		// sending it on behalf of this one would be wrong either way.
		Send4WC_Api_Client::forget_token();
		self::remember_handshake( $result );

		// Tell the workspace what this store has — its order statuses and
		// product categories — so its flow builder can offer them straight
		// away. A failure here does not undo the connection: the hourly sync
		// retries.
		Send4WC_Store_Sync::push_inventory();

		return $result;
	}
}
