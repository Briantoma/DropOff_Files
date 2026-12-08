<?php
/**
 * Activation, deactivation and database schema.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Activator {

	public static function activate(): void {
		self::install();
		Dropoff_Files_Router::add_rules();
		flush_rewrite_rules();
		update_option( 'dropoff_files_rewrite_version', Dropoff_Files_Router::REWRITE_VERSION );
	}

	/**
	 * Deactivation keeps everything (drop-offs, tables, files); only the page's URL rule goes.
	 */
	public static function deactivate(): void {
		global $wp_rewrite;
		// The rule was added on init of this very request: drop it before flushing,
		// otherwise /dropoff/ URLs would keep routing to a plugin that is no longer active.
		foreach ( array_keys( $wp_rewrite->extra_rules_top ) as $rule ) {
			if ( str_starts_with( $rule, '^' . Dropoff_Files_Post_Type::URL_BASE . '/' ) ) {
				unset( $wp_rewrite->extra_rules_top[ $rule ] );
			}
		}
		flush_rewrite_rules();
		delete_option( 'dropoff_files_rewrite_version' );
	}

	/**
	 * Applies schema changes after an update installed without re-activation.
	 * Runs on plugins_loaded, before rewrite rules exist: Router::maybe_flush() handles those.
	 */
	public static function maybe_upgrade(): void {
		if ( get_option( 'dropoff_files_db_version' ) !== DROPOFF_FILES_DB_VERSION ) {
			self::install();
		}
	}

	private static function install(): void {
		$previous = (int) get_option( 'dropoff_files_db_version', 0 );
		self::create_tables();
		if ( $previous && $previous < 3 ) {
			// 0.5: owner emails. Files uploaded before are not announced all at once.
			global $wpdb;
			$wpdb->query( 'UPDATE ' . self::files_table() . " SET notified = 1 WHERE status = 'ready'" ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		}
		Dropoff_Files_Settings::add_defaults();
		Dropoff_Files_Storage::ensure_dirs();
	}

	public static function files_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dropoff_files_files';
	}

	public static function uploaders_table(): string {
		global $wpdb;
		return $wpdb->prefix . 'dropoff_files_uploaders';
	}

	private static function create_tables(): void {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset   = $wpdb->get_charset_collate();
		$files     = self::files_table();
		$uploaders = self::uploaders_table();

		// One row per browser (anonymous uploader) and drop-off. The secret key (cookie and
		// personal link) is stored only as a SHA-256 hash; the folder on disk is the row id.
		// dbDelta is picky: two spaces after PRIMARY KEY, one field per line.
		dbDelta(
			"CREATE TABLE {$uploaders} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dropoff_id bigint(20) unsigned NOT NULL,
  key_hash char(64) NOT NULL,
  key_sealed varchar(255) NOT NULL DEFAULT '',
  name varchar(80) NOT NULL DEFAULT '',
  comment text NOT NULL,
  last_notified datetime DEFAULT NULL,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY key_hash (key_hash),
  KEY dropoff_id (dropoff_id)
) {$charset};"
		);

		// status 'uploading' reserves the declared size while chunks arrive, so parallel uploads
		// cannot slip past the limits; the unique key makes overwriting a stored name impossible.
		dbDelta(
			"CREATE TABLE {$files} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  dropoff_id bigint(20) unsigned NOT NULL,
  uploader_id bigint(20) unsigned NOT NULL,
  original_name varchar(255) NOT NULL,
  stored_name varchar(255) NOT NULL,
  mime varchar(100) NOT NULL DEFAULT '',
  kind varchar(10) NOT NULL DEFAULT '',
  size bigint(20) unsigned NOT NULL DEFAULT 0,
  crc32 char(8) NOT NULL DEFAULT '',
  comment varchar(500) NOT NULL DEFAULT '',
  status varchar(10) NOT NULL DEFAULT 'uploading',
  notified tinyint(1) unsigned NOT NULL DEFAULT 0,
  created_at datetime NOT NULL,
  updated_at datetime NOT NULL,
  PRIMARY KEY  (id),
  UNIQUE KEY uploader_stored (uploader_id,stored_name(191)),
  KEY dropoff_uploader (dropoff_id,uploader_id)
) {$charset};"
		);

		update_option( 'dropoff_files_db_version', DROPOFF_FILES_DB_VERSION, false );
	}
}
