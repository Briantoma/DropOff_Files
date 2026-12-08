<?php
/**
 * Filesystem layout:
 *   wp-content/uploads/dropoff-files/                     no listing, no scripts, noindex
 *   wp-content/uploads/dropoff-files/{random}/            deny all web access (files go through PHP)
 *   wp-content/uploads/dropoff-files/{random}/_tmp/       partial uploads
 *   wp-content/uploads/dropoff-files/{random}/{token}/{uploader row id}/
 * The ZIP folder (phase 4) sits beside {random}, not inside it.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Storage {

	const BASE_DIR   = 'dropoff-files';
	const TMP_DIR    = '_tmp';
	const KEY_OPTION = 'dropoff_files_storage_key';

	/** Token alphabet and length (base64url of 16 random bytes = 22 chars, 128 bits). */
	const TOKEN_PATTERN = '/^[A-Za-z0-9_-]{22,}$/';

	const DISK_USAGE_TRANSIENT = 'dropoff_files_disk_usage';

	const HEADER = "# DropOff Files - generated file, do not edit.\n";

	public static function base_dir(): string {
		return trailingslashit( wp_upload_dir( null, false )['basedir'] ) . self::BASE_DIR;
	}

	public static function base_url(): string {
		return trailingslashit( wp_upload_dir( null, false )['baseurl'] ) . self::BASE_DIR;
	}

	/**
	 * The private folder holding every drop-off. Its random name is created once and kept.
	 */
	public static function files_dir(): string {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( ! self::is_valid_token( $key ) ) {
			$key = self::generate_token();
			update_option( self::KEY_OPTION, $key, false );
		}
		return self::base_dir() . '/' . $key;
	}

	public static function tmp_dir(): string {
		return self::files_dir() . '/' . self::TMP_DIR;
	}

	public static function dropoff_dir( string $token ): string {
		return self::files_dir() . '/' . $token;
	}

	public static function generate_token(): string {
		return rtrim( strtr( base64_encode( random_bytes( 16 ) ), '+/', '-_' ), '=' );
	}

	public static function is_valid_token( string $token ): bool {
		return 1 === preg_match( self::TOKEN_PATTERN, $token );
	}

	/**
	 * Creates the base, private and temp folders with their protection files.
	 * Safe to call repeatedly; protection files are always rewritten.
	 */
	public static function ensure_dirs(): bool {
		$base  = self::base_dir();
		$files = self::files_dir();

		if ( ! wp_mkdir_p( $base ) || ! wp_mkdir_p( $files ) || ! wp_mkdir_p( self::tmp_dir() ) ) {
			return false;
		}

		self::write_file( $base . '/.htaccess', self::base_htaccess() );
		self::write_file( $base . '/index.html', '' );
		self::write_file( $files . '/.htaccess', self::HEADER . "Require all denied\n" );
		self::write_file( $files . '/index.html', '' );

		return true;
	}

	/**
	 * Rules inherited by everything under the base folder: no listing, no script execution,
	 * no indexing, and only .zip (phase 4 archives) may ever be served.
	 */
	private static function base_htaccess(): string {
		return self::HEADER . <<<'HTACCESS'
Options -Indexes

<IfModule mod_headers.c>
	Header set X-Robots-Tag "noindex, nofollow"
	Header set X-Content-Type-Options "nosniff"
</IfModule>

# Only these extensions are ever served from here: any other is refused.
<FilesMatch "\.(?!(?i:zip|html)$)[^.]*$">
	Require all denied
</FilesMatch>

# Never execute anything stored here, including double extensions such as name.php.jpg.
<FilesMatch "(?i)(\.(php\d?|phtml|phar|pht|pl|py|cgi|sh|shtml|asp|aspx|jsp)(\.|$)|^\.ht)">
	Require all denied
</FilesMatch>
<IfModule mod_php.c>
	php_flag engine off
</IfModule>

HTACCESS;
	}

	public static function create_dropoff_dir( string $token ): bool {
		if ( ! self::is_valid_token( $token ) || ! self::ensure_dirs() ) {
			return false;
		}
		return wp_mkdir_p( self::dropoff_dir( $token ) );
	}

	/**
	 * Regenerating a link renames the drop-off folder: uploader sub-folders move with it.
	 * Creates the new folder when the old one does not exist.
	 */
	public static function rename_dropoff_dir( string $old_token, string $new_token ): bool {
		if ( ! self::is_valid_token( $new_token ) ) {
			return false;
		}
		$new_dir = self::dropoff_dir( $new_token );
		if ( file_exists( $new_dir ) ) {
			return false;
		}
		$old_dir = self::is_valid_token( $old_token ) ? self::dropoff_dir( $old_token ) : '';
		if ( '' !== $old_dir && is_dir( $old_dir ) ) {
			return rename( $old_dir, $new_dir );
		}
		return self::create_dropoff_dir( $new_token );
	}

	public static function delete_dropoff_dir( string $token ): bool {
		if ( ! self::is_valid_token( $token ) ) {
			return false;
		}
		$deleted = self::delete_tree( self::dropoff_dir( $token ) );
		delete_transient( self::DISK_USAGE_TRANSIENT );
		return $deleted;
	}

	/**
	 * Recursively deletes a folder, refusing anything outside the plugin's base folder.
	 */
	public static function delete_tree( string $dir ): bool {
		$base = realpath( self::base_dir() );
		$real = realpath( $dir );
		if ( false === $base || false === $real || ! is_dir( $real ) ) {
			return false;
		}
		if ( $real !== $base && ! str_starts_with( $real, $base . DIRECTORY_SEPARATOR ) ) {
			return false;
		}

		$items = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $items as $item ) {
			$item->isDir() && ! $item->isLink() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
		}

		return rmdir( $real );
	}

	/**
	 * Total bytes on disk under the plugin folder (files, partial uploads, ZIPs), cached an hour.
	 * Shown in the settings; upload limits will use the files table instead (fast, exact).
	 */
	public static function disk_usage( bool $refresh = false ): int {
		if ( ! $refresh ) {
			$cached = get_transient( self::DISK_USAGE_TRANSIENT );
			if ( false !== $cached ) {
				return (int) $cached;
			}
		}

		$total = 0;
		$base  = self::base_dir();
		if ( is_dir( $base ) ) {
			$items = new RecursiveIteratorIterator(
				new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS )
			);
			foreach ( $items as $item ) {
				if ( $item->isFile() ) {
					$total += $item->getSize();
				}
			}
		}

		set_transient( self::DISK_USAGE_TRANSIENT, $total, HOUR_IN_SECONDS );
		return $total;
	}

	private static function write_file( string $path, string $content ): void {
		if ( ! file_exists( $path ) || file_get_contents( $path ) !== $content ) {
			file_put_contents( $path, $content, LOCK_EX );
		}
	}
}
