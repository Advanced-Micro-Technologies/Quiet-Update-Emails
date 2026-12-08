<?php
/**
 * PHPUnit bootstrap: loads the WordPress test suite with the plugin active.
 *
 * @package QuietUpdateEmails
 */

$que_root = dirname( __DIR__ );

if ( ! file_exists( $que_root . '/vendor/autoload.php' ) ) {
	fwrite( STDERR, "Run `composer install` first.\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	exit( 1 );
}

// Defines WP_PHPUNIT__DIR and loads the PHPUnit polyfills.
require_once $que_root . '/vendor/autoload.php';

if ( ! getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) || ! file_exists( getenv( 'WP_PHPUNIT__TESTS_CONFIG' ) ) ) {
	putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );
}

$que_tests_dir = getenv( 'WP_PHPUNIT__DIR' );

require_once $que_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $que_root ) {
		require $que_root . '/quiet-update-emails.php';
	}
);

require $que_tests_dir . '/includes/bootstrap.php';

require_once __DIR__ . '/class-que-testcase.php';
