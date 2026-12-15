<?php
/**
 * Update log storage and retention.
 *
 * @package QuietUpdateEmails
 */

namespace ProAdvanced\UpdateEmails;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores the update log in a single, non-autoloaded option.
 *
 * Adding an entry means reading the whole log, appending and writing it back.
 * Two requests doing that at the same moment would each start from the same
 * copy and the second write would drop the first one's entry, so every write
 * happens under a short lock and re-reads the log from the database first.
 *
 * Entries are kept oldest first. Each entry is an array:
 *
 *   t      int    Unix timestamp (UTC) of when the entry was recorded.
 *   type   string 'core', 'plugin' or 'theme'.
 *   item   string Plugin file, theme directory, or '' for core.
 *   name   string Display name at the time of the update.
 *   old    string Version before the update, '' when unknown.
 *   new    string Version after the update (or the version attempted), '' when unknown.
 *   result string 'success', 'failed' or 'rolled_back'.
 *   mode   string 'auto', 'manual' or 'external' (core changed outside WordPress's updater).
 *   code   string Error code or one of this plugin's own detail codes, may be ''.
 *   note   string Error message reported by WordPress, may be ''.
 */
class Update_Log {

	/**
	 * Option name (a site option on multisite).
	 */
	const OPTION = 'proadvanced_update_emails_log';

	/**
	 * Option holding the core version seen last (a site option on multisite).
	 */
	const CORE_VERSION_OPTION = 'proadvanced_update_emails_core_version';

	/**
	 * Name of the daily pruning event.
	 */
	const CRON_HOOK = 'proadvanced_update_emails_prune_log';

	/**
	 * Entries older than this many days are deleted.
	 */
	const RETENTION_DAYS = 90;

	/**
	 * Hard cap on the number of stored entries, as a safety net.
	 */
	const MAX_ENTRIES = 500;

	/**
	 * Maximum stored length of a note.
	 */
	const NOTE_MAX_LENGTH = 300;

	/**
	 * Name of the write lock. WordPress stores it as the option "<name>.lock".
	 */
	const LOCK_NAME = 'proadvanced_update_emails_log';

	/**
	 * Seconds after which a lock left behind by a request that died is ignored.
	 */
	const LOCK_TIMEOUT = 30;

	/**
	 * Longest time, in seconds, to wait for another request to finish writing.
	 */
	const LOCK_WAIT = 3;

	/**
	 * Whether logging is switched on.
	 *
	 * @return bool
	 */
	public static function is_enabled() {
		return (bool) Settings::get( 'log_enabled' );
	}

	/**
	 * Returns all stored entries, oldest first.
	 *
	 * @return array[]
	 */
	public static function get_entries() {
		$entries = Settings::is_network() ? get_site_option( self::OPTION, array() ) : get_option( self::OPTION, array() );

		if ( ! is_array( $entries ) ) {
			return array();
		}

		return array_values( array_filter( $entries, 'is_array' ) );
	}

	/**
	 * Appends entries, then prunes and saves the log.
	 *
	 * @param array[] $new_entries Entries to add.
	 * @return void
	 */
	public static function add( array $new_entries ) {
		if ( ! $new_entries || ! self::is_enabled() ) {
			return;
		}

		$locked = self::lock();

		try {
			$entries = self::get_fresh_entries();

			foreach ( $new_entries as $entry ) {
				if ( is_array( $entry ) ) {
					$entries[] = self::sanitize_entry( $entry );
				}
			}

			self::save( self::prune_entries( $entries ) );
		} finally {
			self::unlock( $locked );
		}
	}

	/**
	 * Deletes expired entries. Runs on the daily event and before the log is shown.
	 *
	 * @return void
	 */
	public static function prune() {
		// Cheap look first, so viewing the log does not take the lock when nothing has expired.
		$entries = self::get_entries();

		if ( count( self::prune_entries( $entries ) ) === count( $entries ) ) {
			return;
		}

		$locked = self::lock();

		try {
			$entries = self::get_fresh_entries();
			$pruned  = self::prune_entries( $entries );

			if ( count( $pruned ) !== count( $entries ) ) {
				self::save( $pruned );
			}
		} finally {
			self::unlock( $locked );
		}
	}

	/**
	 * Deletes the whole log.
	 *
	 * @return void
	 */
	public static function clear() {
		$locked = self::lock();

		try {
			if ( Settings::is_network() ) {
				delete_site_option( self::OPTION );
			} else {
				delete_option( self::OPTION );
			}
		} finally {
			self::unlock( $locked );
		}
	}

	/**
	 * Returns the core version seen last, or '' if none was recorded yet.
	 *
	 * The option is small and autoloaded on a single site, so this costs no
	 * database query on a normal page load.
	 *
	 * @return string
	 */
	public static function get_known_core_version() {
		$version = Settings::is_network() ? get_site_option( self::CORE_VERSION_OPTION, '' ) : get_option( self::CORE_VERSION_OPTION, '' );

		return is_scalar( $version ) ? (string) $version : '';
	}

	/**
	 * Records the core version now installed. Used after WordPress's own updater changed it.
	 *
	 * @param string $version Core version.
	 * @return void
	 */
	public static function set_known_core_version( $version ) {
		$version = self::clean( $version, 40 );

		if ( '' === $version ) {
			return;
		}

		if ( Settings::is_network() ) {
			update_site_option( self::CORE_VERSION_OPTION, $version );
		} else {
			update_option( self::CORE_VERSION_OPTION, $version, true );
		}
	}

	/**
	 * Records the core version now installed and returns the one recorded before.
	 *
	 * Runs under the log's lock and reads the stored value straight from the
	 * database, so when several requests notice the same change at once, only
	 * one of them gets the previous version back and logs it.
	 *
	 * @param string $version Core version now installed.
	 * @return string The version recorded before, or '' if it was the same or
	 *                none was recorded yet.
	 */
	public static function swap_known_core_version( $version ) {
		$version = self::clean( $version, 40 );

		if ( '' === $version ) {
			return '';
		}

		$locked = self::lock();

		try {
			$known = self::read_core_version_from_database();

			if ( $known === $version ) {
				/*
				 * Already recorded, so the copy this request read was out of date. With
				 * a persistent object cache that copy is shared by every request, so
				 * correct it here; otherwise each later request would end up here too.
				 */
				self::refresh_cached_core_version( $version );

				return '';
			}

			self::set_known_core_version( $version );

			return $known;
		} finally {
			self::unlock( $locked );
		}
	}

	/**
	 * Whether WordPress's own core updater is running, on this or another request.
	 *
	 * While it runs, the new files are already in place before WordPress
	 * announces the update, so a request in between would see a new version
	 * that WordPress has not recorded yet. Core_Upgrader holds the lock
	 * "core_updater" for the whole update. It is read straight from the
	 * database because WordPress writes it without updating the option cache.
	 *
	 * @return bool
	 */
	public static function is_core_update_running() {
		global $wpdb;

		// On multisite, core is updated from the network admin, which runs as the main site.
		$table = is_multisite() ? $wpdb->get_blog_prefix( get_main_site_id() ) . 'options' : $wpdb->options;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Must bypass the cache; the table name comes from $wpdb.
		$locked_at = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$table} WHERE option_name = %s LIMIT 1", 'core_updater.lock' ) );

		// Core_Upgrader treats its lock as abandoned after 15 minutes.
		return $locked_at > time() - 15 * MINUTE_IN_SECONDS;
	}

	/**
	 * Keeps the daily pruning event in step with the "log enabled" setting.
	 *
	 * Runs on init because a must-use install has no activation hook. On
	 * multisite the log is network-wide, so only the main site carries the event.
	 *
	 * @return void
	 */
	public static function maybe_schedule() {
		if ( is_multisite() && ! is_main_site() ) {
			return;
		}

		$scheduled = wp_next_scheduled( self::CRON_HOOK );

		if ( self::is_enabled() ) {
			if ( ! $scheduled ) {
				wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
			}
		} elseif ( $scheduled ) {
			wp_clear_scheduled_hook( self::CRON_HOOK );
		}
	}

	/**
	 * Removes the daily pruning event. Runs on deactivation.
	 *
	 * On multisite the event lives on the main site, which is not the current
	 * site when the plugin is deactivated from WP-CLI with a sub-site's --url.
	 *
	 * @return void
	 */
	public static function unschedule() {
		$switched = self::switch_to_main_site();

		wp_clear_scheduled_hook( self::CRON_HOOK );

		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * Takes the write lock, waiting briefly if another request holds it.
	 *
	 * Uses WordPress's own upgrader lock, which is an atomic database insert and
	 * so works across processes and servers. On multisite the lock always lives
	 * on the main site, because the log is network-wide.
	 *
	 * @return bool True if the lock was taken. False if it could not be taken in
	 *              time; the caller then writes anyway, which is no worse than
	 *              having no lock, rather than dropping the entry.
	 */
	private static function lock() {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$switched = self::switch_to_main_site();
		$deadline = microtime( true ) + self::LOCK_WAIT;
		$locked   = false;

		do {
			// WordPress checks an existing lock's age through the option cache, which may be out of date.
			self::forget_cached( self::LOCK_NAME . '.lock', false );

			$locked = \WP_Upgrader::create_lock( self::LOCK_NAME, self::LOCK_TIMEOUT );
			if ( $locked ) {
				break;
			}

			usleep( 50000 );
		} while ( microtime( true ) < $deadline );

		if ( $switched ) {
			restore_current_blog();
		}

		return (bool) $locked;
	}

	/**
	 * Releases the write lock.
	 *
	 * @param bool $locked Whether lock() took the lock.
	 * @return void
	 */
	private static function unlock( $locked ) {
		if ( ! $locked ) {
			return;
		}

		$switched = self::switch_to_main_site();

		\WP_Upgrader::release_lock( self::LOCK_NAME );

		if ( $switched ) {
			restore_current_blog();
		}
	}

	/**
	 * On multisite, switches to the main site unless already there.
	 *
	 * @return bool Whether a switch happened and must be undone.
	 */
	private static function switch_to_main_site() {
		if ( ! is_multisite() || is_main_site() ) {
			return false;
		}

		switch_to_blog( get_main_site_id() );

		return true;
	}

	/**
	 * Reads the log straight from the database, ignoring any copy this request
	 * loaded earlier. Call only while holding the lock.
	 *
	 * @return array[]
	 */
	private static function get_fresh_entries() {
		self::forget_cached( self::OPTION, Settings::is_network() );

		return self::get_entries();
	}

	/**
	 * Drops an option from WordPress's in-memory cache so the next read hits the database.
	 *
	 * @param string $option  Option name.
	 * @param bool   $network Whether it is a network option.
	 * @return void
	 */
	private static function forget_cached( $option, $network ) {
		if ( $network ) {
			$network_id     = get_current_network_id();
			$group          = 'site-options';
			$cache_key      = "$network_id:$option";
			$notoptions_key = "$network_id:notoptions";
		} else {
			$group          = 'options';
			$cache_key      = $option;
			$notoptions_key = 'notoptions';
		}

		wp_cache_delete( $cache_key, $group );

		// WordPress also remembers options it found missing.
		$notoptions = wp_cache_get( $notoptions_key, $group );
		if ( is_array( $notoptions ) && isset( $notoptions[ $option ] ) ) {
			unset( $notoptions[ $option ] );
			wp_cache_set( $notoptions_key, $notoptions, $group );
		}
	}

	/**
	 * Reads the recorded core version from the database, bypassing every cache.
	 *
	 * The option is autoloaded, so on a single site WordPress serves it from the
	 * cached list of all autoloaded options, which another request may have
	 * changed since. Dropping just this option from that list is not possible
	 * without rewriting the whole list, so the row is read directly.
	 *
	 * @return string
	 */
	private static function read_core_version_from_database() {
		global $wpdb;

		if ( Settings::is_network() ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must bypass the cache; see above.
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s AND site_id = %d LIMIT 1", self::CORE_VERSION_OPTION, get_current_network_id() ) );
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Must bypass the cache; see above.
			$value = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::CORE_VERSION_OPTION ) );
		}

		$value = maybe_unserialize( $value );

		return is_scalar( $value ) ? (string) $value : '';
	}

	/**
	 * Replaces an out-of-date cached copy of the recorded core version.
	 *
	 * Calling update_option() would not help: it compares with the stale cached value,
	 * writes a row that already holds the new value, sees no change and leaves
	 * the cache alone.
	 *
	 * @param string $version Core version stored in the database.
	 * @return void
	 */
	private static function refresh_cached_core_version( $version ) {
		$network = Settings::is_network();

		// Network options, and a single-site copy that is not autoloaded, are cached on their own.
		self::forget_cached( self::CORE_VERSION_OPTION, $network );

		if ( $network ) {
			return;
		}

		// On a single site the option is autoloaded, so it also sits in the cached list of all autoloaded options.
		$alloptions = wp_load_alloptions( true );

		if ( is_array( $alloptions ) && isset( $alloptions[ self::CORE_VERSION_OPTION ] ) ) {
			$alloptions[ self::CORE_VERSION_OPTION ] = $version;
			wp_cache_set( 'alloptions', $alloptions, 'options' );
		}
	}

	/**
	 * Drops expired entries and enforces the entry cap.
	 *
	 * @param array[] $entries Entries, oldest first.
	 * @return array[]
	 */
	private static function prune_entries( array $entries ) {
		$cutoff = time() - ( self::RETENTION_DAYS * DAY_IN_SECONDS );
		$kept   = array();

		foreach ( $entries as $entry ) {
			if ( isset( $entry['t'] ) && (int) $entry['t'] >= $cutoff ) {
				$kept[] = $entry;
			}
		}

		if ( count( $kept ) > self::MAX_ENTRIES ) {
			$kept = array_slice( $kept, -self::MAX_ENTRIES );
		}

		return $kept;
	}

	/**
	 * Writes the log without autoloading it.
	 *
	 * @param array[] $entries Entries, oldest first.
	 * @return void
	 */
	private static function save( array $entries ) {
		if ( Settings::is_network() ) {
			// Network options live in the sitemeta table and are never autoloaded.
			update_site_option( self::OPTION, $entries );
		} else {
			update_option( self::OPTION, $entries, false );
		}
	}

	/**
	 * Reduces an entry to the known fields with safe values.
	 *
	 * @param array $entry Raw entry.
	 * @return array
	 */
	private static function sanitize_entry( array $entry ) {
		$type   = isset( $entry['type'] ) ? $entry['type'] : '';
		$result = isset( $entry['result'] ) ? $entry['result'] : '';
		$mode   = isset( $entry['mode'] ) ? $entry['mode'] : '';

		return array(
			't'      => isset( $entry['t'] ) ? (int) $entry['t'] : time(),
			'type'   => in_array( $type, array( 'core', 'plugin', 'theme' ), true ) ? $type : 'plugin',
			'item'   => self::clean( isset( $entry['item'] ) ? $entry['item'] : '', 200 ),
			'name'   => self::clean( isset( $entry['name'] ) ? $entry['name'] : '', 200 ),
			'old'    => self::clean( isset( $entry['old'] ) ? $entry['old'] : '', 40 ),
			'new'    => self::clean( isset( $entry['new'] ) ? $entry['new'] : '', 40 ),
			'result' => in_array( $result, array( 'success', 'failed', 'rolled_back' ), true ) ? $result : 'failed',
			'mode'   => in_array( $mode, array( 'auto', 'external' ), true ) ? $mode : 'manual',
			'code'   => self::clean( isset( $entry['code'] ) ? $entry['code'] : '', 80 ),
			'note'   => self::clean( isset( $entry['note'] ) ? $entry['note'] : '', self::NOTE_MAX_LENGTH ),
		);
	}

	/**
	 * Turns a value into a plain, single-line string of limited length.
	 *
	 * @param mixed $value  Raw value.
	 * @param int   $length Maximum length.
	 * @return string
	 */
	private static function clean( $value, $length ) {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = Settings::sanitize_text( wp_strip_all_tags( (string) $value ) );

		// WordPress provides mb_substr() even when the mbstring extension is missing.
		return mb_substr( $value, 0, $length );
	}
}
