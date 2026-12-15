<?php
/**
 * Which automatic update emails WordPress sends with the plugin active.
 *
 * The emails are produced by WordPress's own WP_Automatic_Updater code and
 * caught by the test suite's mock mailer, so these tests check what really
 * reaches wp_mail(), not just what the plugin's filters return.
 *
 * @package QuietUpdateEmails
 */

/**
 * Email suppression and pass-through.
 */
class Test_Email_Filters extends QUE_TestCase {

	/**
	 * Runs WordPress's plugin/theme email step for a set of results.
	 *
	 * @param array $results Results keyed by 'plugin' and/or 'theme'.
	 * @return void
	 */
	private function run_plugin_theme_emails( array $results ) {
		$this->call_updater( 'after_plugin_theme_update', array( $results ) );
	}

	/**
	 * Runs WordPress's core email step.
	 *
	 * @param string $type   'success', 'fail', 'critical' or 'manual'.
	 * @param mixed  $result Update result.
	 * @return void
	 */
	private function run_core_email( $type, $result = null ) {
		$this->call_updater( 'send_email', array( $type, $this->core_offer(), $result ) );
	}

	/*
	 * Core.
	 */

	public function test_core_success_email_is_suppressed_by_default() {
		$this->run_core_email( 'success', '99.0' );

		$this->assertCount( 0, $this->sent_emails() );
	}

	public function test_core_success_email_is_sent_when_enabled() {
		$this->save_settings( array( 'core_success' => true ) );

		$this->run_core_email( 'success', '99.0' );

		$this->assertCount( 1, $this->sent_emails() );
		$this->assertStringContainsString( 'Your site has updated to WordPress', $this->sent_subjects()[0] );
	}

	public function test_core_failure_email_is_sent_by_default() {
		$this->run_core_email( 'fail', new WP_Error( 'download_failed', 'Download failed.' ) );

		$this->assertCount( 1, $this->sent_emails() );
	}

	public function test_core_critical_email_is_sent_by_default() {
		$this->run_core_email( 'critical', new WP_Error( 'copy_failed', 'Could not copy files.' ) );

		$this->assertCount( 1, $this->sent_emails() );
	}

	public function test_core_failure_email_can_be_suppressed() {
		$this->save_settings( array( 'core_fail' => false ) );

		$this->run_core_email( 'fail', new WP_Error( 'download_failed', 'Download failed.' ) );

		$this->assertCount( 0, $this->sent_emails() );
	}

	public function test_core_update_available_email_is_sent_by_default() {
		$this->assertTrue( apply_filters( 'send_core_update_notification_email', true, $this->core_offer() ) );
	}

	public function test_core_update_available_email_can_be_suppressed() {
		$this->save_settings( array( 'core_available' => false ) );

		$this->assertFalse( apply_filters( 'send_core_update_notification_email', true, $this->core_offer() ) );
	}

	/*
	 * Plugins.
	 */

	public function test_plugin_success_email_is_suppressed_by_default() {
		$this->run_plugin_theme_emails(
			array(
				'plugin' => array(
					$this->item_result( 'plugin', 'alpha/alpha.php', true ),
					$this->item_result( 'plugin', 'beta/beta.php', true ),
				),
			)
		);

		$this->assertCount( 0, $this->sent_emails() );
	}

	public function test_plugin_success_email_is_sent_when_enabled() {
		$this->save_settings( array( 'plugin_success' => true ) );

		$this->run_plugin_theme_emails(
			array( 'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true ) ) )
		);

		$this->assertCount( 1, $this->sent_emails() );
		$this->assertStringContainsString( 'Some plugins were automatically updated', $this->sent_subjects()[0] );
	}

	public function test_plugin_failure_email_is_sent_by_default() {
		$this->run_plugin_theme_emails(
			array(
				'plugin' => array(
					$this->item_result( 'plugin', 'alpha/alpha.php', new WP_Error( 'download_failed', 'Download failed.' ) ),
				),
			)
		);

		$this->assertCount( 1, $this->sent_emails() );
		$this->assertStringContainsString( 'failed to update', $this->sent_subjects()[0] );
	}

	public function test_plugin_batch_with_one_failure_still_sends_email() {
		$this->run_plugin_theme_emails(
			array(
				'plugin' => array(
					$this->item_result( 'plugin', 'alpha/alpha.php', true ),
					$this->item_result( 'plugin', 'beta/beta.php', new WP_Error( 'download_failed', 'Download failed.' ) ),
				),
			)
		);

		$this->assertCount( 1, $this->sent_emails() );
	}

	public function test_plugin_failure_email_can_be_suppressed() {
		$this->save_settings( array( 'plugin_fail' => false ) );

		$this->run_plugin_theme_emails(
			array(
				'plugin' => array(
					$this->item_result( 'plugin', 'alpha/alpha.php', new WP_Error( 'download_failed', 'Download failed.' ) ),
				),
			)
		);

		$this->assertCount( 0, $this->sent_emails() );
	}

	/*
	 * Themes.
	 */

	public function test_theme_success_email_is_suppressed_by_default() {
		$this->run_plugin_theme_emails(
			array( 'theme' => array( $this->item_result( 'theme', 'gamma', true ) ) )
		);

		$this->assertCount( 0, $this->sent_emails() );
	}

	public function test_theme_success_email_is_sent_when_enabled() {
		$this->save_settings( array( 'theme_success' => true ) );

		$this->run_plugin_theme_emails(
			array( 'theme' => array( $this->item_result( 'theme', 'gamma', true ) ) )
		);

		$this->assertCount( 1, $this->sent_emails() );
		$this->assertStringContainsString( 'Some themes were automatically updated', $this->sent_subjects()[0] );
	}

	public function test_theme_failure_email_is_sent_by_default() {
		$this->run_plugin_theme_emails(
			array(
				'theme' => array( $this->item_result( 'theme', 'gamma', new WP_Error( 'download_failed', 'Download failed.' ) ) ),
			)
		);

		$this->assertCount( 1, $this->sent_emails() );
	}

	public function test_theme_failure_email_can_be_suppressed() {
		$this->save_settings( array( 'theme_fail' => false ) );

		$this->run_plugin_theme_emails(
			array(
				'theme' => array( $this->item_result( 'theme', 'gamma', new WP_Error( 'download_failed', 'Download failed.' ) ) ),
			)
		);

		$this->assertCount( 0, $this->sent_emails() );
	}

	/*
	 * Mixed runs and other plugins.
	 */

	public function test_theme_failure_is_reported_when_plugin_successes_are_suppressed() {
		$this->run_plugin_theme_emails(
			array(
				'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true ) ),
				'theme'  => array( $this->item_result( 'theme', 'gamma', new WP_Error( 'download_failed', 'Download failed.' ) ) ),
			)
		);

		$sent = $this->sent_emails();
		$this->assertCount( 1, $sent );
		$this->assertStringContainsString( 'gamma', $sent[0]->body );
		$this->assertStringNotContainsString( 'alpha', $sent[0]->body );
	}

	public function test_an_email_suppressed_elsewhere_is_never_turned_back_on() {
		$this->save_settings(
			array(
				'core_success'   => true,
				'plugin_success' => true,
				'theme_success'  => true,
			)
		);
		add_filter( 'auto_plugin_update_send_email', '__return_false', 5 );
		add_filter( 'auto_theme_update_send_email', '__return_false', 5 );
		add_filter( 'auto_core_update_send_email', '__return_false', 5 );

		$this->run_plugin_theme_emails(
			array(
				'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true ) ),
				'theme'  => array( $this->item_result( 'theme', 'gamma', true ) ),
			)
		);
		$this->run_core_email( 'success', '99.0' );

		$this->assertCount( 0, $this->sent_emails() );
	}

	public function test_debug_email_is_suppressed_by_default_and_follows_wordpress_when_asked() {
		$this->assertFalse( apply_filters( 'automatic_updates_send_debug_email', true ) );

		$this->save_settings( array( 'debug_email' => 'follow' ) );

		$this->assertTrue( apply_filters( 'automatic_updates_send_debug_email', true ) );
		$this->assertFalse( apply_filters( 'automatic_updates_send_debug_email', false ) );
	}

	/*
	 * Recipients and subject tags.
	 */

	public function test_failure_email_goes_to_override_recipients_with_subject_tag() {
		$this->save_settings(
			array(
				'recipients'   => 'ops@example.com, alerts@example.com',
				'subject_tags' => true,
			)
		);

		$this->run_plugin_theme_emails(
			array(
				'plugin' => array(
					$this->item_result( 'plugin', 'alpha/alpha.php', new WP_Error( 'download_failed', 'Download failed.' ) ),
				),
			)
		);

		$sent = $this->sent_emails();
		$this->assertCount( 1, $sent );
		$this->assertSame( '[UPDATE FAILED] ', substr( $sent[0]->subject, 0, 16 ) );

		$to = wp_list_pluck( $sent[0]->to, 0 );
		$this->assertSame( array( 'ops@example.com', 'alerts@example.com' ), $to );
	}

	public function test_override_recipients_reach_other_filters_as_a_string() {
		$this->save_settings( array( 'recipients' => 'ops@example.com, alerts@example.com' ) );

		$email = apply_filters(
			'auto_plugin_theme_update_email',
			array(
				'to'      => 'admin@example.org',
				'subject' => 'Subject',
				'body'    => 'Body',
				'headers' => '',
			),
			'fail',
			array(),
			array()
		);

		$this->assertSame( 'ops@example.com, alerts@example.com', $email['to'] );
	}
}
