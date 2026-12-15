<?php
/**
 * Site Health status and the PROADVANCED_UPDATE_EMAILS constant.
 *
 * @package QuietUpdateEmails
 */

use ProAdvanced\UpdateEmails\Settings;
use ProAdvanced\UpdateEmails\Site_Health;

/**
 * Site Health label and constant validation.
 */
class Test_Site_Health_And_Constant extends QUE_TestCase {

	public function test_site_health_label_counts_the_suppressed_emails() {
		// By default the three "all succeeded" emails and the debug email are suppressed.
		$result = ( new Site_Health() )->run_test();
		$this->assertSame( 'Quiet Update Emails is suppressing 4 of 9 update emails', $result['label'] );

		$this->save_settings(
			array(
				'core_success'   => true,
				'plugin_success' => true,
				'theme_success'  => true,
				'debug_email'    => 'follow',
			)
		);
		$result = ( new Site_Health() )->run_test();
		$this->assertSame( 'Quiet Update Emails is not suppressing any update emails', $result['label'] );
	}

	/**
	 * A constant cannot be undefined, so this runs in its own process.
	 *
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_invalid_constant_values_are_ignored_and_do_not_lock_the_field() {
		define(
			'PROADVANCED_UPDATE_EMAILS',
			array(
				'debug_email'  => 'always',
				'recipients'   => 123,
				'tag_ok'       => array( 'x' ),
				'subject_tags' => true,
				'core_fail'    => false,
			)
		);

		$this->assertSame( array( 'subject_tags', 'core_fail' ), array_keys( Settings::get_constant() ) );
		$this->assertSame( array( 'debug_email', 'recipients', 'tag_ok' ), Settings::get_ignored_constant_keys() );
		$this->assertFalse( Settings::is_locked( 'debug_email' ) );
		$this->assertTrue( Settings::is_locked( 'subject_tags' ) );
		$this->assertSame( 'suppress', Settings::get( 'debug_email' ) );
		$this->assertFalse( Settings::get( 'core_fail' ) );
	}
}
