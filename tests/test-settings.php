<?php
/**
 * Saving and validating the plugin's settings.
 *
 * @package QuietUpdateEmails
 */

use ProAdvanced\UpdateEmails\Settings;

/**
 * Settings storage.
 */
class Test_Settings extends QUE_TestCase {

	/**
	 * Writes the option directly, as `wp option update` (or `wp site option
	 * update`) does. The registered sanitize callback still runs.
	 *
	 * @param array $value Option value.
	 * @return void
	 */
	private function write_option( array $value ) {
		if ( Settings::is_network() ) {
			update_site_option( Settings::OPTION, $value );
		} else {
			update_option( Settings::OPTION, $value );
		}
	}

	public function test_partial_write_keeps_the_other_saved_settings() {
		$this->write_option(
			array(
				'recipients'     => 'ops@example.com',
				'plugin_success' => '1',
			)
		);

		// The documented WP-CLI example, run later with different keys.
		$this->write_option(
			array(
				'subject_tags' => true,
				'tag_ok'       => '[OK]',
			)
		);

		$settings = Settings::get_all();
		$this->assertSame( 'ops@example.com', $settings['recipients'] );
		$this->assertTrue( $settings['plugin_success'] );
		$this->assertTrue( $settings['subject_tags'] );
		$this->assertSame( '[OK]', $settings['tag_ok'] );
	}

	public function test_keys_never_saved_keep_following_the_defaults() {
		$this->write_option( array( 'recipients' => 'ops@example.com' ) );

		$this->assertSame( array( 'recipients' => 'ops@example.com' ), Settings::get_saved() );
		$this->assertSame( Settings::defaults()['tag_failed'], Settings::get( 'tag_failed' ) );
	}

	public function test_a_full_form_submission_still_turns_settings_off() {
		$this->write_option(
			array(
				'plugin_success' => '1',
				'recipients'     => 'ops@example.com',
			)
		);

		// The settings form sends every key, with "0" for an unticked box and '' for an emptied field.
		$this->write_option(
			array(
				'plugin_success' => '0',
				'recipients'     => '',
			)
		);

		$this->assertFalse( Settings::get( 'plugin_success' ) );
		$this->assertSame( '', Settings::get( 'recipients' ) );
	}

	public function test_percent_signs_in_subject_tags_are_kept() {
		$this->save_settings(
			array(
				'tag_failed' => '[100%FA <b>FAILED</b>]',
				'tag_ok'     => '%20 done %',
			)
		);

		$this->assertSame( '[100%FA FAILED]', Settings::get( 'tag_failed' ) );
		$this->assertSame( '%20 done %', Settings::get( 'tag_ok' ) );
	}

	public function test_sanitize_text_matches_sanitize_text_field_apart_from_percent_signs() {
		$this->assertSame( 'a b', Settings::sanitize_text( "  a\n\t<script>x</script>b  " ) );
		$this->assertSame( sanitize_text_field( "  a\n\t<script>x</script>b  " ), Settings::sanitize_text( "  a\n\t<script>x</script>b  " ) );
		$this->assertSame( '50%ab off', Settings::sanitize_text( '50%ab off' ) );
		$this->assertSame( '%', Settings::sanitize_text( "\x01%" ) );
		$this->assertSame( '', Settings::sanitize_text( array( 'x' ) ) );
	}
}
