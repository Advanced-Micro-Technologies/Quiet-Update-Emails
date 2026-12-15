<?php
/**
 * Entries the plugin records in its update log.
 *
 * @package QuietUpdateEmails
 */

use ProAdvanced\UpdateEmails\Update_Log;
use ProAdvanced\UpdateEmails\Update_Tracker;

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

	public function test_percent_signs_in_error_notes_are_kept() {
		$this->complete_automatic_run(
			array(
				'plugin' => array(
					$this->item_result( 'plugin', 'alpha/alpha.php', new WP_Error( 'disk_full', 'Disk is 100%FA full at /tmp/a%20b' ) ),
				),
			)
		);

		$this->assertSame( 'Disk is 100%FA full at /tmp/a%20b', Update_Log::get_entries()[0]['note'] );
	}

	public function test_plugin_replaced_by_an_uploaded_zip_is_logged_by_its_plugin_file() {
		$folder = 'que-upload-test';
		$dir    = WP_PLUGIN_DIR . '/' . $folder;

		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/helper.php', "<?php\n// No plugin header.\n" );
		file_put_contents( $dir . '/main.php', "<?php\n/*\nPlugin Name: QUE Upload Test\nVersion: 1.0.0\n*/\n" );

		$hook_extra = array(
			'type'   => 'plugin',
			'action' => 'install',
		);

		// The hooks Plugin_Upgrader::install() fires when an uploaded ZIP replaces an installed plugin.
		apply_filters( 'upgrader_source_selection', '/tmp/upgrade/abc/' . $folder . '/', '/tmp/upgrade/abc', null, $hook_extra );
		do_action(
			'upgrader_overwrote_package',
			'/tmp/upload.zip',
			array(
				'Name'    => 'QUE Upload Test',
				'Version' => '2.0.0',
			),
			'plugin'
		);

		unlink( $dir . '/helper.php' );
		unlink( $dir . '/main.php' );
		rmdir( $dir );

		$entries = Update_Log::get_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( $folder . '/main.php', $entries[0]['item'] );
		$this->assertSame( '1.0.0', $entries[0]['old'] );
		$this->assertSame( '2.0.0', $entries[0]['new'] );
		$this->assertSame( 'uploaded', $entries[0]['code'] );
	}

	public function test_update_after_a_background_run_that_updated_nothing_is_logged_as_manual() {
		// Keep WordPress's own background update run, and its calls to WordPress.org, out of the test.
		remove_action( 'wp_maybe_auto_update', 'wp_maybe_auto_update' );
		remove_action( 'upgrader_process_complete', array( 'Language_Pack_Upgrader', 'async_upgrade' ), 20 );
		remove_action( 'upgrader_process_complete', 'wp_version_check', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_plugins', 10 );
		remove_action( 'upgrader_process_complete', 'wp_update_themes', 10 );

		/*
		 * A background run that tried a core update and skipped it (locked or
		 * already current): WordPress fires pre_auto_update, but not
		 * automatic_updates_complete, because nothing was updated.
		 */
		do_action( 'pre_auto_update', 'core', $this->core_offer(), ABSPATH );
		do_action( 'wp_maybe_auto_update' );

		$this->assertSame( array(), Update_Log::get_entries() );

		// A manual plugin update later in the same request.
		$extra = array(
			'plugin' => 'hello.php',
			'type'   => 'plugin',
			'action' => 'update',
		);
		apply_filters( 'upgrader_package_options', array( 'hook_extra' => $extra ) );
		apply_filters( 'upgrader_pre_download', false, 'https://example.org/hello.zip', null, $extra );
		apply_filters( 'upgrader_install_package_result', array( 'destination_name' => 'hello' ), $extra );
		do_action( 'upgrader_process_complete', null, $extra );

		$entries = Update_Log::get_entries();
		$this->assertCount( 1, $entries );
		$this->assertSame( 'hello.php', $entries[0]['item'] );
		$this->assertSame( 'manual', $entries[0]['mode'] );
	}

	/**
	 * Removes the recorded core version, as on a site that never ran 3.1.
	 *
	 * @return void
	 */
	private function forget_core_version() {
		if ( is_multisite() ) {
			delete_site_option( Update_Log::CORE_VERSION_OPTION );
		} else {
			delete_option( Update_Log::CORE_VERSION_OPTION );
		}
	}

	public function test_first_run_records_the_core_version_without_logging() {
		$this->forget_core_version();

		( new Update_Tracker() )->record_external_core_update( '7.1.5' );

		$this->assertSame( '7.1.5', Update_Log::get_known_core_version() );
		$this->assertSame( array(), Update_Log::get_entries() );
	}

	public function test_core_update_made_outside_wordpress_is_logged_as_external() {
		Update_Log::set_known_core_version( '7.1.5' );

		$tracker = new Update_Tracker();
		$tracker->record_external_core_update( '7.2' );
		// Later requests on the same version log nothing more.
		$tracker->record_external_core_update( '7.2' );

		$this->assertSame(
			array(
				array(
					'type'   => 'core',
					'item'   => '',
					'name'   => 'WordPress',
					'old'    => '7.1.5',
					'new'    => '7.2',
					'result' => 'success',
					'mode'   => 'external',
					'code'   => 'external',
					'note'   => '',
				),
			),
			$this->entries_without_time()
		);
		$this->assertSame( '7.2', Update_Log::get_known_core_version() );
	}

	public function test_change_already_recorded_by_another_request_is_not_logged_twice() {
		Update_Log::set_known_core_version( '7.1.5' );

		// Another request recorded 7.2 straight in the database; this one still has 7.1.5 cached.
		global $wpdb;
		if ( is_multisite() ) {
			$wpdb->update( $wpdb->sitemeta, array( 'meta_value' => '7.2' ), array( 'meta_key' => Update_Log::CORE_VERSION_OPTION ) );
		} else {
			$wpdb->update( $wpdb->options, array( 'option_value' => '7.2' ), array( 'option_name' => Update_Log::CORE_VERSION_OPTION ) );
		}
		$this->assertSame( '7.1.5', Update_Log::get_known_core_version() );

		( new Update_Tracker() )->record_external_core_update( '7.2' );

		$this->assertSame( array(), Update_Log::get_entries() );
		// The stale cached copy was corrected, so later requests stop at the cheap comparison.
		$this->assertSame( '7.2', Update_Log::get_known_core_version() );
	}

	public function test_core_update_made_by_wordpress_is_not_also_logged_as_external() {
		Update_Log::set_known_core_version( '7.1.5' );
		remove_action( '_core_updated_successfully', '_redirect_to_about_wordpress' );

		do_action( '_core_updated_successfully', '7.2' );
		Update_Log::clear();

		// The next request starts on 7.2.
		( new Update_Tracker() )->record_external_core_update( '7.2' );

		$this->assertSame( array(), Update_Log::get_entries() );
		$this->assertSame( '7.2', Update_Log::get_known_core_version() );
	}

	public function test_external_core_change_is_not_logged_when_the_log_is_disabled_but_is_still_recorded() {
		$this->save_settings( array( 'log_enabled' => false ) );
		Update_Log::set_known_core_version( '7.1.5' );

		( new Update_Tracker() )->record_external_core_update( '7.2' );

		$this->assertSame( array(), Update_Log::get_entries() );
		$this->assertSame( '7.2', Update_Log::get_known_core_version() );
	}

	public function test_nothing_is_logged_as_external_while_wordpress_updates_core_itself() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		Update_Log::set_known_core_version( '7.1.5' );

		WP_Upgrader::create_lock( 'core_updater', 15 * MINUTE_IN_SECONDS );
		( new Update_Tracker() )->record_external_core_update( '7.2' );
		WP_Upgrader::release_lock( 'core_updater' );

		$this->assertSame( array(), Update_Log::get_entries() );
		$this->assertSame( '7.1.5', Update_Log::get_known_core_version() );
	}

	public function test_deactivating_from_a_sub_site_removes_the_main_sites_pruning_event() {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only.' );
		}

		wp_clear_scheduled_hook( Update_Log::CRON_HOOK );
		wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Update_Log::CRON_HOOK );

		switch_to_blog( self::factory()->blog->create() );
		Update_Log::unschedule();
		restore_current_blog();

		$this->assertFalse( wp_next_scheduled( Update_Log::CRON_HOOK ) );
	}
}
