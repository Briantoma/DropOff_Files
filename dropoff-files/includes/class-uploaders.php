<?php
/**
 * Anonymous uploaders: one row per browser and drop-off, known by a secret key kept in a
 * cookie (and in the personal link). Only the key's SHA-256 is stored.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Uploaders {

	const COOKIE_DAYS = 365;
	const NAME_MAX    = 80;

	/** Rows already resolved in this request, by drop-off ID (null: none). */
	private static array $current = array();

	public static function key_cookie( int $dropoff_id ): string {
		return 'dropoff_files_u_' . $dropoff_id;
	}

	public static function name_cookie( int $dropoff_id ): string {
		return 'dropoff_files_n_' . $dropoff_id;
	}

	/**
	 * Every cookie of the public page is limited to /dropoff/: the rest of the site never gets it.
	 * Not /dropoff/{token}/, so a regenerated link keeps everyone's cookies.
	 */
	public static function cookie_path(): string {
		return (string) ( wp_parse_url( home_url( '/' . Dropoff_Files_Post_Type::URL_BASE . '/' ), PHP_URL_PATH ) ?: '/' );
	}

	/**
	 * Sets (or with '' deletes) a cookie of the public page, for this request too.
	 */
	public static function set_cookie( string $name, string $value, int $days ): void {
		if ( '' === $value ) {
			unset( $_COOKIE[ $name ] );
		} else {
			$_COOKIE[ $name ] = $value;
		}
		if ( headers_sent() ) {
			return;
		}
		setcookie(
			$name,
			$value,
			array(
				'expires'  => '' === $value ? time() - YEAR_IN_SECONDS : time() + $days * DAY_IN_SECONDS,
				'path'     => self::cookie_path(),
				// Secure whenever the site is HTTPS, even behind a proxy that talks HTTP to PHP.
				'secure'   => is_ssl() || str_starts_with( home_url(), 'https://' ),
				'httponly' => true,
				'samesite' => 'Lax',
			)
		);
	}

	private static function cookie( string $name ): string {
		return isset( $_COOKIE[ $name ] ) ? (string) wp_unslash( $_COOKIE[ $name ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
	}

	/**
	 * The uploader of this drop-off holding $key, or null. The row gets ->key (the plain key).
	 */
	public static function by_key( int $dropoff_id, string $key ): ?object {
		if ( ! Dropoff_Files_Storage::is_valid_token( $key ) ) {
			return null;
		}
		global $wpdb;
		$table = Dropoff_Files_Activator::uploaders_table();
		$row   = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$table} WHERE key_hash = %s AND dropoff_id = %d", hash( 'sha256', $key ), $dropoff_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $row ) {
			return null;
		}
		if ( '' === (string) $row->key_sealed ) {
			// Uploaders from before 0.9: their link becomes available to the admin on their next visit.
			$row->key_sealed = Dropoff_Files_Post_Type::seal( $key );
			$wpdb->update( $table, array( 'key_sealed' => $row->key_sealed ), array( 'id' => (int) $row->id ) );
		}
		$row->key = $key;
		return $row;
	}

	/**
	 * The uploader of this browser (cookie), or null before the first upload.
	 */
	public static function current( int $dropoff_id ): ?object {
		if ( ! array_key_exists( $dropoff_id, self::$current ) ) {
			self::$current[ $dropoff_id ] = self::by_key( $dropoff_id, self::cookie( self::key_cookie( $dropoff_id ) ) );
		}
		return self::$current[ $dropoff_id ];
	}

	/**
	 * Makes $key's uploader the one of this browser (personal link). False if the key is unknown.
	 */
	public static function adopt( int $dropoff_id, string $key ): bool {
		$row = self::by_key( $dropoff_id, $key );
		if ( ! $row ) {
			return false;
		}
		self::set_cookie( self::key_cookie( $dropoff_id ), $key, self::COOKIE_DAYS );
		self::set_cookie( self::name_cookie( $dropoff_id ), $row->name, self::COOKIE_DAYS );
		self::$current[ $dropoff_id ] = $row;
		return true;
	}

	/**
	 * The name shown on the page: the uploader's, else the one this browser typed, else ''.
	 */
	public static function current_name( int $dropoff_id ): string {
		$row = self::current( $dropoff_id );
		return $row ? (string) $row->name : self::clean_name( self::cookie( self::name_cookie( $dropoff_id ) ) );
	}

	public static function clean_name( string $name ): string {
		return mb_substr( sanitize_text_field( $name ), 0, self::NAME_MAX );
	}

	/**
	 * Remembers the name in this browser and, once an uploader exists, renames it.
	 */
	public static function set_name( int $dropoff_id, string $name ): void {
		self::set_cookie( self::name_cookie( $dropoff_id ), $name, self::COOKIE_DAYS );
		$row = self::current( $dropoff_id );
		if ( $row && $row->name !== $name ) {
			global $wpdb;
			$wpdb->update( Dropoff_Files_Activator::uploaders_table(), array( 'name' => $name, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $row->id ) );
			$row->name = $name;
			Dropoff_Files_Upload::changed( $dropoff_id, (int) $row->id ); // The name is the uploader's ZIP folder.
		}
	}

	/**
	 * The uploader of this browser, created on the first upload (phase 3). Null without a name.
	 */
	public static function current_or_create( int $dropoff_id ): ?object {
		$row  = self::current( $dropoff_id );
		$name = self::current_name( $dropoff_id );
		if ( $row || '' === $name ) {
			return $row;
		}
		global $wpdb;
		$key = Dropoff_Files_Storage::generate_token();
		$now = current_time( 'mysql', true );
		$ok  = $wpdb->insert(
			Dropoff_Files_Activator::uploaders_table(),
			array(
				'dropoff_id' => $dropoff_id,
				'key_hash'   => hash( 'sha256', $key ),
				'key_sealed' => Dropoff_Files_Post_Type::seal( $key ),
				'name'       => $name,
				'comment'    => '',
				'created_at' => $now,
				'updated_at' => $now,
			)
		);
		if ( ! $ok ) {
			return null;
		}
		self::set_cookie( self::key_cookie( $dropoff_id ), $key, self::COOKIE_DAYS );
		unset( self::$current[ $dropoff_id ] );
		return self::current( $dropoff_id );
	}

	/**
	 * The personal link of any uploader, for the admin; '' until it is known (see by_key()).
	 */
	public static function admin_link( int $dropoff_id, object $row ): string {
		$key = Dropoff_Files_Post_Type::unseal( (string) ( $row->key_sealed ?? '' ) );
		return Dropoff_Files_Storage::is_valid_token( $key ) && hash_equals( (string) $row->key_hash, hash( 'sha256', $key ) )
			? add_query_arg( 'u', $key, Dropoff_Files_Post_Type::page_url( $dropoff_id ) )
			: '';
	}

	public static function personal_link( int $dropoff_id, object $row ): string {
		return add_query_arg( 'u', $row->key, Dropoff_Files_Post_Type::page_url( $dropoff_id ) );
	}
}
