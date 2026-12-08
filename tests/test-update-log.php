<?php
/**
 * Entries the plugin records in its update log.
 *
 * @package QuietUpdateEmails
 */

use ProAdvanced\UpdateEmails\Update_Log;

/**
 * Update log recording.
 */
class Test_Update_Log extends QUE_TestCase {

	/**
	 * Fires the action WordPress runs at the end of a background update run.
	 *
	 * @param array $results Results keyed by 'core', 'plugin' and 'theme'.
	 * @return void
	 */
	private function complete_automatic_run( array $results ) {
		do_action( 'automatic_updates_complete', $results );
	}

	/**
	 * Returns the logged entries without their timestamps.
	 *
	 * @return array[]
	 */
	private function entries_without_time() {
		return array_map(
			static function ( $entry ) {
				unset( $entry['t'] );
				return $entry;
			},
			Update_Log::get_entries()
		);
	}

	public function test_automatic_plugin_and_theme_updates_are_logged() {
		$this->complete_automatic_run(
			array(
				'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true, '1.0.0', '1.1.0' ) ),
				'theme'  => array( $this->item_result( 'theme', 'gamma', true, '2.0', '2.1' ) ),
			)
		);

		$this->assertSame(
			array(
				array(
					'type'   => 'plugin',
					'item'   => 'alpha/alpha.php',
					'name'   => 'Plugin alpha/alpha.php',
					'old'    => '1.0.0',
					'new'    => '1.1.0',
					'result' => 'success',
					'mode'   => 'auto',
					'code'   => '',
					'note'   => '',
				),
				array(
					'type'   => 'theme',
					'item'   => 'gamma',
					'name'   => 'Theme gamma',
					'old'    => '2.0',
					'new'    => '2.1',
					'result' => 'success',
					'mode'   => 'auto',
					'code'   => '',
					'note'   => '',
				),
			),
			$this->entries_without_time()
		);
	}

	public function test_successful_updates_are_logged_even_though_their_email_is_suppressed() {
		$results = array(
			'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true ) ),
		);

		$this->call_updater( 'after_plugin_theme_update', array( $results ) );
		$this->complete_automatic_run( $results );

		$this->assertCount( 0, $this->sent_emails() );
		$this->assertCount( 1, Update_Log::get_entries() );
	}

	public function test_failed_automatic_update_is_logged_with_its_reason() {
		$this->complete_automatic_run(
			array(
				'plugin' => array(
					$this->item_result( 'plugin', 'alpha/alpha.php', new WP_Error( 'download_failed', 'Download failed.' ) ),
				),
			)
		);

		$entries = Update_Log::get_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'failed', $entries[0]['result'] );
		$this->assertSame( 'download_failed', $entries[0]['code'] );
		$this->assertSame( 'Download failed.', $entries[0]['note'] );
		$this->assertSame( '1.1.0', $entries[0]['new'] );
	}

	public function test_failure_without_a_wp_error_is_logged_without_a_reason() {
		$this->complete_automatic_run(
			array( 'theme' => array( $this->item_result( 'theme', 'gamma', null ) ) )
		);

		$entries = Update_Log::get_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'failed', $entries[0]['result'] );
		$this->assertSame( 'no_reason', $entries[0]['code'] );
	}

	public function test_fatal_error_rollback_is_logged_as_rolled_back() {
		$error = new WP_Error( 'plugin_update_fatal_error_rollback_successful', 'The update caused a fatal error. The previous version was restored.' );

		$this->complete_automatic_run(
			array( 'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', $error ) ) )
		);

		$entries = Update_Log::get_entries();
		$this->assertSame( 'rolled_back', $entries[0]['result'] );
		$this->assertSame( 'plugin_update_fatal_error_rollback_successful', $entries[0]['code'] );
	}

	public function test_automatic_core_update_is_logged() {
		$running = get_bloginfo( 'version' );

		$this->complete_automatic_run(
			array(
				'core' => array(
					(object) array(
						'item'     => $this->core_offer( '99.0' ),
						'result'   => '99.0',
						'name'     => 'WordPress 99.0',
						'messages' => array(),
					),
				),
			)
		);

		$entries = $this->entries_without_time();
		$this->assertSame(
			array(
				array(
					'type'   => 'core',
					'item'   => '',
					'name'   => 'WordPress',
					'old'    => $running,
					'new'    => '99.0',
					'result' => 'success',
					'mode'   => 'auto',
					'code'   => '',
					'note'   => '',
				),
			),
			$entries
		);
	}

	public function test_failed_automatic_core_update_is_logged() {
		$this->complete_automatic_run(
			array(
				'core' => array(
					(object) array(
						'item'     => $this->core_offer( '99.0' ),
						'result'   => new WP_Error( 'download_failed', 'Download failed.' ),
						'name'     => 'WordPress 99.0',
						'messages' => array(),
					),
				),
			)
		);

		$entries = Update_Log::get_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'failed', $entries[0]['result'] );
		$this->assertSame( 'download_failed', $entries[0]['code'] );
		$this->assertSame( '99.0', $entries[0]['new'] );
	}

	public function test_manual_plugin_update_is_logged() {
		$extra = array(
			'plugin' => 'hello.php',
			'type'   => 'plugin',
			'action' => 'update',
		);

		// WordPress's own follow-up work after an update would contact WordPress.org.
		remove_action( 'upgrader_process_complete', array( 'Language_Pack_Upgrader', 'async_upgrade' ), 20 );
		remove_action( 'upgrader_process_complete', 'wp_version_check', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_plugins', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_themes', 10 );

		// The hooks WP_Upgrader fires, in order, for one successful plugin update.
		apply_filters( 'upgrader_package_options', array( 'hook_extra' => $extra ) );
		apply_filters( 'upgrader_pre_download', false, 'https://example.org/hello.zip', null, $extra );
		apply_filters( 'upgrader_install_package_result', array( 'destination_name' => 'hello' ), $extra );
		do_action( 'upgrader_process_complete', null, $extra );

		$entries = Update_Log::get_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'plugin', $entries[0]['type'] );
		$this->assertSame( 'hello.php', $entries[0]['item'] );
		$this->assertSame( 'Hello Dolly', $entries[0]['name'] );
		$this->assertSame( 'success', $entries[0]['result'] );
		$this->assertSame( 'manual', $entries[0]['mode'] );
	}

	public function test_nothing_is_logged_when_the_log_is_disabled() {
		$this->save_settings( array( 'log_enabled' => false ) );

		$this->complete_automatic_run(
			array( 'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true ) ) )
		);

		$this->assertSame( array(), Update_Log::get_entries() );
	}

	public function test_new_entries_are_appended_and_clear_empties_the_log() {
		$this->complete_automatic_run(
			array( 'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true ) ) )
		);
		$this->complete_automatic_run(
			array( 'plugin' => array( $this->item_result( 'plugin', 'beta/beta.php', true ) ) )
		);

		$this->assertSame( array( 'alpha/alpha.php', 'beta/beta.php' ), wp_list_pluck( Update_Log::get_entries(), 'item' ) );

		Update_Log::clear();

		$this->assertSame( array(), Update_Log::get_entries() );
	}

	public function test_entries_older_than_the_retention_period_are_pruned() {
		$old    = time() - ( Update_Log::RETENTION_DAYS + 1 ) * DAY_IN_SECONDS;
		$recent = time() - DAY_IN_SECONDS;

		Update_Log::add(
			array(
				array(
					't'      => $old,
					'type'   => 'plugin',
					'item'   => 'old/old.php',
					'result' => 'success',
				),
				array(
					't'      => $recent,
					'type'   => 'plugin',
					'item'   => 'recent/recent.php',
					'result' => 'success',
				),
			)
		);

		$this->assertSame( array( 'recent/recent.php' ), wp_list_pluck( Update_Log::get_entries(), 'item' ) );
	}

	public function test_log_is_not_autoloaded() {
		if ( is_multisite() ) {
			$this->markTestSkipped( 'On multisite the log is a network option, which is never autoloaded.' );
		}

		$this->complete_automatic_run(
			array( 'plugin' => array( $this->item_result( 'plugin', 'alpha/alpha.php', true ) ) )
		);

		$this->assertArrayNotHasKey( Update_Log::OPTION, wp_load_alloptions() );
	}
}
