<?php
/**
 * Asking an admin to update when Send4 needs a newer plugin.
 *
 * @package Send4WC
 */

/**
 * WordPress.org cannot force an update, so the minimum version is the only way
 * left to ask. The notice has to reach someone who can act on it, stay
 * where guideline 11 allows it, go away when dismissed, and never stand
 * between an order and Send4.
 */
class Send4WC_Minimum_Version_Test extends Send4WC_Test_Case {

	/**
	 * An administrator who can update plugins, on any network shape.
	 *
	 * @var int
	 */
	private $admin_id;

	/**
	 * Start every test with nothing stored and nobody dismissed.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		delete_option( Send4WC_Minimum_Version::OPTION );

		$this->admin_id = self::factory()->user->create( array( 'role' => 'administrator' ) );

		// On a network only a super admin may update plugins.
		if ( is_multisite() ) {
			grant_super_admin( $this->admin_id );
		}

		wp_set_current_user( $this->admin_id );
		set_current_screen( 'plugins' );
	}

	/**
	 * Undo the screen and the stored answer.
	 *
	 * @return void
	 */
	public function tear_down() {
		delete_option( Send4WC_Minimum_Version::OPTION );
		set_current_screen( 'front' );
		$_REQUEST = array();

		parent::tear_down();
	}

	/**
	 * Store what a handshake would have said.
	 *
	 * @param string $minimum Minimum version.
	 * @param string $message Message, '' for none.
	 * @return void
	 */
	private function requireVersion( $minimum, $message = 'Send4 needs version 9.0.0 or newer of this plugin.' ) {
		$plugin = array( 'minimum_version' => $minimum );

		if ( '' !== $message ) {
			$plugin['message'] = $message;
		}

		Send4WC_Minimum_Version::remember(
			array(
				'client' => array( 'name' => 'Stogas UAB' ),
				'store'  => array(),
				'plugin' => $plugin,
			)
		);
	}

	/**
	 * What the notice hook prints.
	 *
	 * @return string
	 */
	private function notice() {
		ob_start();
		Send4WC_Minimum_Version::render();

		return (string) ob_get_clean();
	}

	public function test_a_site_below_the_minimum_is_asked_to_update() {
		$this->requireVersion( '9.0.0' );

		$html = $this->notice();

		$this->assertStringContainsString( 'Send4 needs version 9.0.0 or newer of this plugin.', $html );
		$this->assertStringContainsString( 'update-core.php', $html, 'The notice links to where the update is.' );
		$this->assertStringContainsString( Send4WC_Minimum_Version::DISMISS_ACTION, $html );
	}

	public function test_a_site_at_the_minimum_is_not_asked() {
		$this->requireVersion( SEND4WC_VERSION );

		$this->assertSame( '', $this->notice() );
	}

	/**
	 * Send4's default minimum is 0.0.0: nobody is asked anything.
	 *
	 * @return void
	 */
	public function test_the_default_minimum_asks_nobody() {
		$this->requireVersion( '0.0.0' );

		$this->assertNull( Send4WC_Minimum_Version::unmet() );
		$this->assertSame( '', $this->notice() );
	}

	/**
	 * A Send4 that sends no minimum (or stopped sending one) must not leave an
	 * old one nagging.
	 *
	 * @return void
	 */
	public function test_a_handshake_without_a_minimum_forgets_the_stored_one() {
		$this->requireVersion( '9.0.0' );

		Send4WC_Minimum_Version::remember(
			array(
				'client' => array( 'name' => 'Stogas UAB' ),
				'store'  => array(),
				'plugin' => null,
			)
		);

		$this->assertSame( '', Send4WC_Minimum_Version::stored()['minimum_version'] );
		$this->assertSame( '', Send4WC_Minimum_Version::stored()['message'] );
		$this->assertNull( Send4WC_Minimum_Version::unmet() );
		$this->assertSame( '', $this->notice() );
	}

	/**
	 * Whatever arrives is only a version if it looks like one.
	 *
	 * @return void
	 */
	public function test_an_unreadable_minimum_is_ignored() {
		$this->requireVersion( '<script>' );

		$this->assertSame( '', Send4WC_Minimum_Version::stored()['minimum_version'] );
		$this->assertSame( '', Send4WC_Minimum_Version::stored()['message'], 'A message without a minimum is never kept.' );
		$this->assertNull( Send4WC_Minimum_Version::unmet() );
		$this->assertSame( '', $this->notice() );
	}

	/**
	 * Disconnecting ends the notice: an update would change nothing for a store
	 * with no connection, and the hourly sync that could clear it stops.
	 *
	 * @return void
	 */
	public function test_disconnecting_ends_the_notice_and_forgets_the_minimum() {
		$this->requireVersion( '9.0.0' );
		$this->assertNotSame( '', $this->notice() );

		Send4WC_Settings::disconnect();

		$this->assertSame( '', $this->notice() );
		$this->assertFalse( get_option( Send4WC_Minimum_Version::OPTION, false ) );
	}

	/**
	 * However the credentials went, a site without them shows no notice.
	 *
	 * @return void
	 */
	public function test_a_site_without_credentials_shows_no_notice() {
		$this->requireVersion( '9.0.0' );

		Send4WC_Settings::update_connection( array( 'client_secret' => '' ) );

		$this->assertSame( '9.0.0', Send4WC_Minimum_Version::unmet() );
		$this->assertSame( '', $this->notice() );
	}

	/**
	 * Send4's message is product copy, shown as text: no markup survives.
	 *
	 * @return void
	 */
	public function test_the_message_is_shown_as_plain_text() {
		$this->requireVersion( '9.0.0', 'Update <a href="https://evil.example">here</a> <script>alert(1)</script>now.' );

		$html = $this->notice();

		$this->assertStringNotContainsString( 'evil.example', $html );
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( 'Update here now.', $html );
	}

	/**
	 * Without Send4's message the plugin says it in the admin's own language.
	 *
	 * @return void
	 */
	public function test_without_a_message_the_plugin_uses_its_own_words() {
		$this->requireVersion( '9.0.0', '' );

		$this->assertStringContainsString( 'Send4 needs version 9.0.0 or newer of this plugin.', $this->notice() );
	}

	/**
	 * Guideline 11: the Plugins screen and our own screen, nowhere else.
	 *
	 * @return void
	 */
	public function test_it_shows_only_on_the_plugins_screen_and_ours() {
		$this->requireVersion( '9.0.0' );

		set_current_screen( 'dashboard' );
		$this->assertSame( '', $this->notice(), 'Not on the WordPress dashboard.' );

		set_current_screen( 'edit-post' );
		$this->assertSame( '', $this->notice(), 'Not on the posts list.' );

		set_current_screen( 'woocommerce_page_' . Send4WC_Admin::PAGE_SLUG );
		$this->assertNotSame( '', $this->notice(), 'On the Send4 screen.' );

		// The prefix is built from the parent's translated menu title, so only
		// the slug at the end can be relied on.
		set_current_screen( 'parduotuve_page_' . Send4WC_Admin::PAGE_SLUG );
		$this->assertNotSame( '', $this->notice(), 'On the Send4 screen in another language.' );

		set_current_screen( 'woocommerce_page_' . Send4WC_Admin::PAGE_SLUG . '-lookalike' );
		$this->assertSame( '', $this->notice(), 'Not on a screen that merely starts like ours.' );
	}

	/**
	 * The notice asks for an update, so it goes to whoever can do one.
	 *
	 * @return void
	 */
	public function test_someone_who_cannot_update_plugins_is_not_asked() {
		$this->requireVersion( '9.0.0' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );

		$this->assertSame( '', $this->notice() );
	}

	/**
	 * Dismissing hides it for that person until the minimum rises again.
	 *
	 * @return void
	 */
	public function test_dismissing_lasts_until_the_minimum_rises() {
		$this->requireVersion( '9.0.0' );

		$this->dismiss();

		$this->assertSame( '', $this->notice(), 'Dismissed for 9.0.0.' );

		$this->requireVersion( '9.1.0', 'Send4 needs version 9.1.0 or newer of this plugin.' );

		$this->assertStringContainsString( '9.1.0', $this->notice(), 'A higher minimum is news again.' );
	}

	/**
	 * One admin dismissing it does not hide it from the others.
	 *
	 * @return void
	 */
	public function test_dismissing_is_per_person() {
		$this->requireVersion( '9.0.0' );

		$this->dismiss();

		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );

		if ( is_multisite() ) {
			grant_super_admin( $other );
		}

		wp_set_current_user( $other );

		$this->assertNotSame( '', $this->notice() );
	}

	/**
	 * The Dismiss link carries a nonce, and a request without it does nothing.
	 *
	 * @return void
	 */
	public function test_dismissing_needs_the_nonce() {
		$this->requireVersion( '9.0.0' );

		$_REQUEST['_wpnonce'] = 'not-the-nonce';

		try {
			Send4WC_Minimum_Version::handle_dismiss();
			$this->fail( 'A forged dismissal must not get through.' );
		} catch ( WPDieException $refused ) {
			$this->assertSame( '', (string) get_user_meta( $this->admin_id, Send4WC_Minimum_Version::DISMISSED_META, true ) );
		}
	}

	/**
	 * A minimum is a notice and never a gate: an old plugin keeps sending.
	 *
	 * @return void
	 */
	public function test_a_store_below_the_minimum_still_sends_its_orders() {
		$this->requireVersion( '9.0.0' );

		$this->queueEvent( $this->makeOrder() );
		$this->http->queueToken();
		$this->http->queue202();

		$summary = Send4WC_Delivery::process_queue();

		$this->assertSame( 1, $summary['delivered'] );
		$this->assertCount( 1, $this->http->requestsTo( '/api/integrations/wordpress/store-events' ) );
	}

	/**
	 * Any successful handshake updates what is stored, the screen's included.
	 *
	 * @return void
	 */
	public function test_a_handshake_from_the_screen_stores_the_minimum() {
		$this->http->queueToken();
		$this->http->queueHandshake(
			array( 'order.status.processing' ),
			'Stogas UAB',
			array(),
			array(
				'plugin' => array(
					'minimum_version' => '9.0.0',
					'message'         => 'Update, please.',
				),
			)
		);

		$this->assertIsArray( Send4WC_Connection::handshake( true ) );

		$this->assertSame( '9.0.0', Send4WC_Minimum_Version::stored()['minimum_version'] );
		$this->assertSame( 'Update, please.', Send4WC_Minimum_Version::stored()['message'] );
	}

	/**
	 * The hourly sync does a handshake whether or not anybody opens the Send4
	 * screen, so a store whose admins never do still hears about it.
	 *
	 * @return void
	 */
	public function test_the_hourly_sync_stores_the_minimum() {
		$this->http->queueToken();
		$this->http->queueHandshake(
			array( 'order.status.processing' ),
			'Stogas UAB',
			array(),
			array( 'plugin' => array( 'minimum_version' => '9.0.0' ) )
		);
		$this->http->queueStoreSaved();

		$this->assertTrue( Send4WC_Store_Sync::sync() );

		$this->assertSame( '9.0.0', Send4WC_Minimum_Version::stored()['minimum_version'] );
		$this->assertGreaterThan( time() - MINUTE_IN_SECONDS, Send4WC_Minimum_Version::stored()['checked_at'] );
	}

	/**
	 * And a Send4 that stops asking is heard the same way.
	 *
	 * @return void
	 */
	public function test_the_hourly_sync_clears_a_minimum_send4_no_longer_asks_for() {
		$this->requireVersion( '9.0.0' );

		$this->http->queueToken();
		$this->http->queueHandshake();
		$this->http->queueStoreSaved();

		$this->assertTrue( Send4WC_Store_Sync::sync() );

		$this->assertSame( '', Send4WC_Minimum_Version::stored()['minimum_version'] );
		$this->assertSame( '', $this->notice() );
	}

	/**
	 * An outage is not news about the minimum.
	 *
	 * @return void
	 */
	public function test_a_failed_sync_keeps_the_stored_answer() {
		$this->requireVersion( '9.0.0' );

		$this->http->fallback( new WP_Error( 'http_request_failed', 'offline' ) );

		$this->assertWPError( Send4WC_Store_Sync::sync() );

		$this->assertSame( '9.0.0', Send4WC_Minimum_Version::stored()['minimum_version'] );
	}

	/**
	 * Run the Dismiss handler with a valid nonce.
	 *
	 * @return void
	 */
	private function dismiss() {
		$_REQUEST['_wpnonce'] = wp_create_nonce( Send4WC_Minimum_Version::DISMISS_ACTION );

		$spy = static function ( $location ) {
			throw new Send4WC_Minimum_Version_Redirected( (string) $location );
		};

		add_filter( 'wp_redirect', $spy );

		try {
			Send4WC_Minimum_Version::handle_dismiss();
			$this->fail( 'Dismissing should redirect back.' );
		} catch ( Send4WC_Minimum_Version_Redirected $redirect ) {
			$this->assertNotSame( '', $redirect->getMessage() );
		} finally {
			remove_filter( 'wp_redirect', $spy );
		}
	}
}

/**
 * Thrown in place of the exit that follows the Dismiss handler's redirect.
 */
class Send4WC_Minimum_Version_Redirected extends Exception {}
