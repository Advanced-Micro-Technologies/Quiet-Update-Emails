<?php
/**
 * Shared helpers for the Quiet Update Emails tests.
 *
 * @package QuietUpdateEmails
 */

use ProAdvanced\UpdateEmails\Settings;
use ProAdvanced\UpdateEmails\Update_Log;

/**
 * Base test case: clean settings, an empty log and an empty mailbox per test.
 */
abstract class QUE_TestCase extends WP_UnitTestCase {

	/**
	 * Resets plugin state and the mock mailer.
	 *
	 * @return void
	 */
	public function set_up() {
		parent::set_up();

		$this->delete_settings();
		Update_Log::clear();
		reset_phpmailer_instance();
	}

	/**
	 * Saves plugin settings the way the settings screen does (through the
	 * registered sanitize callback). Unset keys keep their defaults.
	 *
	 * @param array $settings Settings to save.
	 * @return void
	 */
	protected function save_settings( array $settings ) {
		$sanitized = Settings::sanitize( $settings );

		if ( Settings::is_network() ) {
			update_site_option( Settings::OPTION, $sanitized );
		} else {
			update_option( Settings::OPTION, $sanitized );
		}
	}

	/**
	 * Removes saved settings, so the defaults apply.
	 *
	 * @return void
	 */
	protected function delete_settings() {
		if ( Settings::is_network() ) {
			delete_site_option( Settings::OPTION );
		} else {
			delete_option( Settings::OPTION );
		}
	}

	/**
	 * Returns the emails sent through wp_mail() since the last reset.
	 *
	 * @return object[] Each has to, cc, bcc, header, subject and body.
	 */
	protected function sent_emails() {
		$sent = tests_retrieve_phpmailer_instance()->mock_sent;

		return array_map(
			static function ( $email ) {
				return (object) $email;
			},
			$sent
		);
	}

	/**
	 * Returns the subject of each sent email.
	 *
	 * @return string[]
	 */
	protected function sent_subjects() {
		return wp_list_pluck( $this->sent_emails(), 'subject' );
	}

	/**
	 * Calls a protected method of WP_Automatic_Updater, the same code path
	 * WordPress takes after a background update run.
	 *
	 * @param string $method Method name.
	 * @param array  $args   Arguments.
	 * @return mixed
	 */
	protected function call_updater( $method, array $args ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$updater    = new WP_Automatic_Updater();
		$reflection = new ReflectionMethod( $updater, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}

		return $reflection->invokeArgs( $updater, $args );
	}

	/**
	 * Builds one plugin or theme result as WP_Automatic_Updater reports it.
	 *
	 * @param string $type   'plugin' or 'theme'.
	 * @param string $item   Plugin file or theme directory.
	 * @param mixed  $result True on success, WP_Error or null on failure.
	 * @param string $old    Version before the update.
	 * @param string $new    Version offered.
	 * @return object
	 */
	protected function item_result( $type, $item, $result, $old = '1.0.0', $new = '1.1.0' ) {
		return (object) array(
			'item'     => (object) array(
				$type             => $item,
				'slug'            => dirname( $item ) === '.' ? $item : dirname( $item ),
				'new_version'     => $new,
				'current_version' => $old,
				'package'         => 'https://example.org/' . $item . '.zip',
			),
			'result'   => $result,
			'name'     => ucfirst( $type ) . ' ' . $item,
			'messages' => array(),
		);
	}

	/**
	 * Builds a core update offer as WP_Automatic_Updater passes it around.
	 *
	 * @param string $version Version offered.
	 * @return object
	 */
	protected function core_offer( $version = '99.0' ) {
		return (object) array(
			'response'        => 'autoupdate',
			'download'        => 'https://example.org/wordpress-' . $version . '.zip',
			'locale'          => 'en_US',
			'current'         => $version,
			'version'         => $version,
			'php_version'     => '7.4',
			'mysql_version'   => '5.5.5',
			'new_bundled'     => '7.1',
			'partial_version' => false,
		);
	}
}
