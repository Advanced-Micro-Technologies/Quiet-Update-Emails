<?php
/**
 * Removes everything Quiet Update Emails stored when the plugin is deleted.
 *
 * @package QuietUpdateEmails
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

// Single site: regular options.
delete_option( 'proadvanced_update_emails_settings' );
delete_option( 'proadvanced_update_emails_log' );
delete_option( 'proadvanced_update_emails_core_version' );

// Multisite: network options. On a single site these calls fall back to delete_option().
delete_site_option( 'proadvanced_update_emails_settings' );
delete_site_option( 'proadvanced_update_emails_log' );
delete_site_option( 'proadvanced_update_emails_core_version' );

// On multisite the write lock and the daily event live on the main site, which
// is not the current site when uninstalling from WP-CLI with a sub-site's --url.
$proadvanced_update_emails_switched = false;
if ( is_multisite() && ! is_main_site() ) {
	switch_to_blog( get_main_site_id() );
	$proadvanced_update_emails_switched = true;
}

// A write lock left behind by a request that died, if any.
delete_option( 'proadvanced_update_emails_log.lock' );

// The daily log pruning event.
wp_clear_scheduled_hook( 'proadvanced_update_emails_prune_log' );

if ( $proadvanced_update_emails_switched ) {
	restore_current_blog();
}
