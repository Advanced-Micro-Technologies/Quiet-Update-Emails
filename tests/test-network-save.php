<?php
/**
 * The network settings save on multisite.
 *
 * @package QuietUpdateEmails
 */

use ProAdvanced\UpdateEmails\Admin_Page;
use ProAdvanced\UpdateEmails\Settings;

/**
 * Stops wp_safe_redirect() before it sends headers and exits.
 */
class QUE_Redirect_Exception extends Exception {}

/**
 * Notices from the network save stay with the super admin who saved.
 */
class Test_Network_Save extends QUE_TestCase {

	/**
	 * A super admin who saves the settings.
	 *
	 * @var int
	 */
	private $saver;

	/**
	 * Logs in a super admin and catches the save's redirect.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'The network save only runs on multisite.' );
		}

		$this->saver = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $this->saver );
		wp_set_current_user( $this->saver );

		$this->reset_settings_errors();
		add_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
	}

	/**
	 * Clears the request and the queued notices.
	 *
	 * @return void
	 */
	public function tear_down() {
		remove_filter( 'wp_redirect', array( $this, 'stop_redirect' ) );
		unset( $_POST[ Settings::OPTION ], $_REQUEST['_wpnonce'] );
		$GLOBALS['wp_settings_errors'] = array();

		parent::tear_down();
	}

	/**
	 * Filter callback that turns the redirect into an exception.
	 *
	 * @param string $location Redirect target.
	 * @return void
	 * @throws QUE_Redirect_Exception Always.
	 */
	public function stop_redirect( $location ) {
		throw new QUE_Redirect_Exception( $location );
	}

	/**
	 * Empties the queued notices, including the one-per-request invalid
	 * recipient warning flag in Settings.
	 *
	 * @return void
	 */
	private function reset_settings_errors() {
		$GLOBALS['wp_settings_errors'] = array();

		$flag = new ReflectionProperty( Settings::class, 'reported_invalid' );
		if ( PHP_VERSION_ID < 80100 ) {
			$flag->setAccessible( true );
		}
		$flag->setValue( null, false );
	}

	/**
	 * Submits the network settings form as the current user.
	 *
	 * @param array $value Submitted settings.
	 * @return string Redirect target.
	 */
	private function save_network_form( array $value ) {
		$_POST[ Settings::OPTION ] = $value;
		$_REQUEST['_wpnonce']      = wp_create_nonce( Settings::GROUP . '-options' );

		try {
			( new Admin_Page() )->save_network_settings();
		} catch ( QUE_Redirect_Exception $redirect ) {
			return $redirect->getMessage();
		}

		$this->fail( 'The network save did not redirect.' );
	}

	/**
	 * Runs what the screen does before settings_errors(), as the current
	 * user, and returns the notices it queued.
	 *
	 * @return array
	 */
	private function notices_on_next_view() {
		$GLOBALS['wp_settings_errors'] = array();

		$restore = new ReflectionMethod( Admin_Page::class, 'restore_network_notices' );
		if ( PHP_VERSION_ID < 80100 ) {
			$restore->setAccessible( true );
		}
		$restore->invoke( null );

		return get_settings_errors();
	}

	public function test_rejected_recipients_are_not_left_in_the_main_sites_settings_errors() {
		$location = $this->save_network_form( array( 'recipients' => 'ops@example.com, ops@internal' ) );

		// Core's Settings screens on the main site read and delete this transient.
		$this->assertFalse( get_transient( 'settings_errors' ) );
		$this->assertSame( Admin_Page::url(), $location );
	}

	public function test_only_the_super_admin_who_saved_sees_the_notice_and_only_once() {
		$this->save_network_form( array( 'recipients' => 'ops@example.com, ops@internal' ) );

		$other = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $other );
		wp_set_current_user( $other );
		$this->assertSame( array(), $this->notices_on_next_view() );

		wp_set_current_user( $this->saver );
		$notices = $this->notices_on_next_view();
		$this->assertCount( 1, $notices );
		$this->assertSame( 'proadvanced_update_emails_invalid_recipient', $notices[0]['code'] );
		$this->assertSame( 'warning', $notices[0]['type'] );
		$this->assertStringContainsString( 'ops@internal', $notices[0]['message'] );

		$this->assertSame( array(), $this->notices_on_next_view() );
	}

	public function test_a_clean_save_shows_settings_saved() {
		$this->save_network_form( array( 'recipients' => 'ops@example.com' ) );

		$notices = $this->notices_on_next_view();
		$this->assertCount( 1, $notices );
		$this->assertSame( 'settings_updated', $notices[0]['code'] );
		$this->assertSame( 'success', $notices[0]['type'] );
		$this->assertSame( 'ops@example.com', Settings::get( 'recipients' ) );
	}
}
