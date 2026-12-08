<?php
/**
 * Uploaded files: name and type checks, limits, unique names, rows of the files table.
 * On disk: {files_dir}/{drop-off token}/{uploader row id}/{stored name}, kept byte for byte.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Files {

	const IMAGE_MAX      = 500 * MB_IN_BYTES;
	const VIDEO_MAX      = 2 * GB_IN_BYTES;
	const MAX_NAME_BYTES = 200;
	const COMMENT_MAX    = 500;
	const ABANDONED_TTL  = DAY_IN_SECONDS;

	/** Extension => [kind, MIME types finfo may report for it]. */
	const TYPES = array(
		'jpg'  => array( 'image', array( 'image/jpeg' ) ),
		'jpeg' => array( 'image', array( 'image/jpeg' ) ),
		'png'  => array( 'image', array( 'image/png' ) ),
		'heic' => array( 'image', array( 'image/heic', 'image/heif' ) ),
		'tif'  => array( 'image', array( 'image/tiff' ) ),
		'tiff' => array( 'image', array( 'image/tiff' ) ),
		// MP4 and MOV share one container format; finfo may report either for both.
		'mp4'  => array( 'video', array( 'video/mp4', 'video/quicktime', 'video/x-m4v' ) ),
		'mov'  => array( 'video', array( 'video/mp4', 'video/quicktime', 'video/x-m4v' ) ),
	);

	/** Shown as thumbnails (the original, scaled by the browser). */
	const PREVIEW_MIMES = array( 'image/jpeg', 'image/png' );
	const THUMB         = 400; // Longest side of an admin thumbnail, in pixels.

	const FORBIDDEN_CHARS = '/[\/\\\\<>:"|?*\x00-\x1F\x7F]/';
	/** A script extension anywhere in the name, such as photo.php.jpg. */
	const SCRIPT_SEGMENT = '/\.(php\d?|phtml|phar|pht|pl|py|cgi|sh|shtml|asp|aspx|jsp|svgz?|html?|htaccess)(\.|$)/i';

	public static function table(): string {
		return Dropoff_Files_Activator::files_table();
	}

	/**
	 * The name as it will be stored (NFC, trimmed), or why it is refused.
	 */
	public static function check_name( string $name ): string|WP_Error {
		if ( ! preg_match( '//u', $name ) ) {
			return new WP_Error( 'name', __( 'The file name is not valid UTF-8.', 'dropoff-files' ) );
		}
		if ( class_exists( 'Normalizer' ) ) {
			// macOS may send decomposed accents (NFD); store the composed form.
			$name = (string) Normalizer::normalize( $name, Normalizer::FORM_C );
		}
		$name = trim( $name );
		if ( '' === $name || strlen( $name ) > self::MAX_NAME_BYTES ) {
			return new WP_Error( 'name', __( 'The file name is empty or too long (200 bytes maximum).', 'dropoff-files' ) );
		}
		if ( preg_match( self::FORBIDDEN_CHARS, $name ) ) {
			return new WP_Error( 'name', __( 'The file name contains a character that is not allowed: / \\ < > : " | ? *', 'dropoff-files' ) );
		}
		if ( str_starts_with( $name, '.' ) || str_ends_with( $name, '.' ) ) {
			return new WP_Error( 'name', __( 'The file name cannot start or end with a dot.', 'dropoff-files' ) );
		}
		if ( preg_match( self::SCRIPT_SEGMENT, $name ) ) {
			return new WP_Error( 'name', __( 'This kind of file is not accepted.', 'dropoff-files' ) );
		}
		if ( null === self::kind( $name ) ) {
			return new WP_Error( 'type', __( 'Only JPEG, PNG, HEIC, TIFF, MP4 and MOV files are accepted.', 'dropoff-files' ) );
		}
		return $name;
	}

	public static function ext( string $name ): string {
		return strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
	}

	/** 'image', 'video', or null for a refused extension. */
	public static function kind( string $name ): ?string {
		return self::TYPES[ self::ext( $name ) ][0] ?? null;
	}

	public static function max_size( string $kind ): int {
		return 'video' === $kind ? self::VIDEO_MAX : self::IMAGE_MAX;
	}

	/**
	 * Real type of an assembled file, read from its content: the MIME type, or why it is refused.
	 */
	public static function detect( string $path, string $name ): string|WP_Error {
		$ext  = self::ext( $name );
		$mime = (string) ( new finfo( FILEINFO_MIME_TYPE ) )->file( $path );
		if ( in_array( $mime, self::TYPES[ $ext ][1] ?? array(), true ) ) {
			return $mime;
		}
		// Older libmagic does not know HEIC: then read the brand of its "ftyp" box ourselves.
		if ( 'heic' === $ext && 'application/octet-stream' === $mime ) {
			$head = (string) file_get_contents( $path, false, null, 0, 12 );
			if ( 'ftyp' === substr( $head, 4, 4 ) && in_array( substr( $head, 8, 4 ), array( 'heic', 'heix', 'heim', 'heis', 'hevc', 'hevx', 'mif1', 'msf1' ), true ) ) {
				return 'image/heic';
			}
		}
		/* translators: %s: detected type such as text/x-php */
		return new WP_Error( 'mime', sprintf( __( 'The file content does not match its extension (detected: %s).', 'dropoff-files' ), $mime ) );
	}

	/* ---------------------------------------------------------------------
	 * Rows
	 * ------------------------------------------------------------------ */

	public static function get( int $id ): ?object {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE id = %d', $id ) ) ?: null; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	/** Ready files of one uploader, newest first. */
	public static function for_uploader( int $uploader_id ): array {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE uploader_id = %d AND status = 'ready' ORDER BY id DESC", $uploader_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	public static function uploader_dir( int $dropoff_id, int $uploader_id ): string {
		return Dropoff_Files_Storage::dropoff_dir( Dropoff_Files_Post_Type::get( $dropoff_id, 'token' ) ) . '/' . $uploader_id;
	}

	public static function abs_path( object $row ): string {
		return self::uploader_dir( (int) $row->dropoff_id, (int) $row->uploader_id ) . '/' . $row->stored_name;
	}

	/** Small JPEG copy for the admin grid, next to the uploader's files so their folder's deletion removes it. */
	public static function thumb_path( object $row ): string {
		return self::uploader_dir( (int) $row->dropoff_id, (int) $row->uploader_id ) . '/_thumbs/' . (int) $row->id . '.jpg';
	}

	/**
	 * The admin thumbnail of a JPEG or PNG, made with GD on first request. The original is only
	 * read. Returns '' when it cannot be made (no GD, not enough memory): the caller shows the original.
	 */
	public static function thumb( object $row ): string {
		$path = self::thumb_path( $row );
		if ( is_file( $path ) ) {
			return $path;
		}
		$src  = self::abs_path( $row );
		$size = function_exists( 'imagecreatetruecolor' ) ? @getimagesize( $src ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $size ) {
			return '';
		}
		// GD holds the whole decoded picture (about 5 bytes a pixel): skip what would exceed memory.
		wp_raise_memory_limit( 'image' );
		$limit = wp_convert_hr_to_bytes( (string) ini_get( 'memory_limit' ) );
		if ( $limit > 0 && $size[0] * $size[1] * 5 + memory_get_usage() > $limit * 0.9 ) {
			return '';
		}
		$image = 'image/png' === $row->mime ? @imagecreatefrompng( $src ) : @imagecreatefromjpeg( $src ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( ! $image ) {
			return '';
		}
		// Phone photos store their rotation in EXIF; browsers apply it to originals, GD does not.
		$turn = array( 3 => 180, 6 => -90, 8 => 90 );
		$exif = 'image/jpeg' === $row->mime && function_exists( 'exif_read_data' ) ? @exif_read_data( $src ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors
		if ( $exif && isset( $turn[ (int) ( $exif['Orientation'] ?? 0 ) ] ) ) {
			$image = imagerotate( $image, $turn[ (int) $exif['Orientation'] ], 0 );
		}
		$w     = imagesx( $image );
		$h     = imagesy( $image );
		$scale = min( 1, self::THUMB / max( $w, $h ) );
		$tw    = max( 1, (int) round( $w * $scale ) );
		$th    = max( 1, (int) round( $h * $scale ) );
		$thumb = imagecreatetruecolor( $tw, $th );
		imagefill( $thumb, 0, 0, imagecolorallocate( $thumb, 255, 255, 255 ) ); // PNG transparency on white.
		imagecopyresampled( $thumb, $image, 0, 0, 0, 0, $tw, $th, $w, $h );
		wp_mkdir_p( dirname( $path ) );
		$tmp = $path . '.' . wp_generate_password( 6, false ) . '.tmp'; // Two requests at once never serve half a file.
		$ok  = imagejpeg( $thumb, $tmp, 80 ) && rename( $tmp, $path );
		if ( is_file( $tmp ) ) {
			unlink( $tmp );
		}
		return $ok ? $path : '';
	}

	/** Partial upload of a reserved row. */
	public static function part_path( int $id ): string {
		return Dropoff_Files_Storage::tmp_dir() . '/' . $id . '.part';
	}

	/**
	 * Reserves a row for a new upload after checking every limit. Files still uploading count,
	 * and a database lock makes check and insert one step, so parallel uploads cannot slip
	 * past a limit. Returns the row, or the reason it is refused.
	 */
	public static function reserve( int $dropoff_id, object $uploader, string $name, int $size ): object { // The row, or a WP_Error.
		global $wpdb;
		$kind = (string) self::kind( $name );
		if ( $size <= 0 ) {
			return new WP_Error( 'size', __( 'The file is empty.', 'dropoff-files' ) );
		}
		if ( $size > self::max_size( $kind ) ) {
			/* translators: %s: size such as 500 MB */
			return new WP_Error( 'size', sprintf( __( 'This file is too large: %s maximum for this type.', 'dropoff-files' ), size_format( self::max_size( $kind ) ) ) );
		}

		$lock = 'dropoff_files_reserve';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new WP_Error( 'busy', __( 'The server is busy. Try again in a moment.', 'dropoff-files' ) );
		}
		try {
			$s     = Dropoff_Files_Settings::get();
			$table = self::table();
			$mine  = $wpdb->get_row( $wpdb->prepare( "SELECT COUNT(*) AS n, COALESCE(SUM(size), 0) AS bytes FROM {$table} WHERE uploader_id = %d", $uploader->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( (int) $mine->n + 1 > $s['max_files'] ) {
				/* translators: %d: number of files */
				return new WP_Error( 'limit', sprintf( __( 'You have reached the limit of %d files on this page.', 'dropoff-files' ), $s['max_files'] ) );
			}
			if ( (int) $mine->bytes + $size > $s['max_gb'] * GB_IN_BYTES ) {
				/* translators: 1: total allowed such as 10 GB, 2: space left such as 1.2 GB */
				return new WP_Error( 'limit', sprintf( __( 'This file would exceed your limit of %1$s on this page (%2$s left).', 'dropoff-files' ), size_format( $s['max_gb'] * GB_IN_BYTES ), size_format( max( 0, $s['max_gb'] * GB_IN_BYTES - (int) $mine->bytes ), 1 ) ) );
			}
			$all = (int) $wpdb->get_var( "SELECT COALESCE(SUM(size), 0) FROM {$table}" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			if ( $all + $size > $s['disk_cap_gb'] * GB_IN_BYTES ) {
				return new WP_Error( 'full', __( 'The storage space for uploads is full. Please contact the person who invited you.', 'dropoff-files' ) );
			}

			$now  = current_time( 'mysql', true );
			$data = array(
				'dropoff_id'    => $dropoff_id,
				'uploader_id'   => (int) $uploader->id,
				'original_name' => $name,
				'stored_name'   => self::free_name( (int) $uploader->id, $name ),
				'kind'          => $kind,
				'size'          => $size,
				'comment'       => '',
				'status'        => 'uploading',
				'created_at'    => $now,
				'updated_at'    => $now,
			);
			if ( ! $wpdb->insert( $table, $data ) ) {
				return new WP_Error( 'db', __( 'The upload could not be recorded. Try again.', 'dropoff-files' ) );
			}
			return self::get( (int) $wpdb->insert_id );
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	/**
	 * $name, or "name (2).ext", "name (3).ext"… : the first one this uploader does not have yet.
	 * Compared without case (the table's collation), so a ZIP never holds two names differing by case.
	 */
	public static function free_name( int $uploader_id, string $name ): string {
		global $wpdb;
		$ext  = pathinfo( $name, PATHINFO_EXTENSION );
		$base = substr( $name, 0, -strlen( $ext ) - 1 );
		$try  = $name;
		for ( $n = 2; $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM ' . self::table() . ' WHERE uploader_id = %d AND stored_name = %s', $uploader_id, $try ) ); $n++ ) { // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			$suffix = ' (' . $n . ').' . $ext;
			// Stay within the name limit: shorten the base, never the suffix.
			$try = mb_strcut( $base, 0, self::MAX_NAME_BYTES - strlen( $suffix ) ) . $suffix;
		}
		return $try;
	}

	/**
	 * Admin: renames a ready file after its comment's first line, keeping its extension; a taken
	 * name gets " (2)". Only the name changes on disk, never the bytes. Returns the new name.
	 */
	public static function rename_to_comment( object $row ): string|WP_Error {
		global $wpdb;
		$ext  = pathinfo( $row->stored_name, PATHINFO_EXTENSION );
		$base = preg_replace( self::FORBIDDEN_CHARS, ' ', strtok( (string) $row->comment, "\r\n" ) ?: '' );
		$base = trim( preg_replace( '/\s+/u', ' ', $base ), ' .' );
		$base = mb_strcut( $base, 0, self::MAX_NAME_BYTES - strlen( $ext ) - 1 );
		$name = self::check_name( rtrim( $base, ' .' ) . '.' . $ext );
		if ( '' === $base || is_wp_error( $name ) ) {
			return is_wp_error( $name ) ? $name : new WP_Error( 'name', __( 'This file has no comment to name it after.', 'dropoff-files' ) );
		}
		// Already named after this comment, numbered or not: renaming again would only bump the number.
		$stem = substr( $name, 0, -strlen( $ext ) - 1 );
		if ( $name === $row->stored_name || preg_match( '/^' . preg_quote( $stem, '/' ) . ' \(\d+\)\.' . preg_quote( $ext, '/' ) . '$/u', $row->stored_name ) ) {
			return $row->stored_name;
		}
		// The same lock as new uploads, so none takes the chosen name meanwhile.
		$lock = 'dropoff_files_reserve';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ) ) {
			return new WP_Error( 'busy', __( 'The server is busy. Try again in a moment.', 'dropoff-files' ) );
		}
		try {
			// A case-only change of its own name is not a clash.
			$name = 0 === strcasecmp( $name, $row->stored_name ) ? $name : self::free_name( (int) $row->uploader_id, $name );
			$from = self::abs_path( $row );
			$to   = dirname( $from ) . '/' . $name;
			if ( ! is_file( $from ) || ( file_exists( $to ) && 0 !== strcasecmp( $name, $row->stored_name ) ) || ! rename( $from, $to ) ) {
				return new WP_Error( 'rename', __( 'The file could not be renamed.', 'dropoff-files' ) );
			}
			self::update( (int) $row->id, array( 'stored_name' => $name ) );
			return $name;
		} finally {
			$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) );
		}
	}

	public static function update( int $id, array $data ): void {
		global $wpdb;
		$wpdb->update( self::table(), $data + array( 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => $id ) );
	}

	/**
	 * Removes a file (or an unfinished upload): its bytes on disk and its row.
	 */
	public static function delete( object $row ): void {
		global $wpdb;
		foreach ( array( self::abs_path( $row ), self::part_path( (int) $row->id ), self::thumb_path( $row ) ) as $path ) {
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}
		$wpdb->delete( self::table(), array( 'id' => (int) $row->id ) );
		delete_transient( Dropoff_Files_Storage::DISK_USAGE_TRANSIENT );
	}

	/**
	 * Uploads left unfinished for a day free their space. Runs at most hourly, from page and
	 * admin loads: no cron needed.
	 */
	public static function maybe_cleanup(): void {
		if ( get_transient( 'dropoff_files_cleanup' ) ) {
			return;
		}
		set_transient( 'dropoff_files_cleanup', 1, HOUR_IN_SECONDS );
		Dropoff_Files_Notify::send_pending(); // Owner emails a closed tab never triggered.
		global $wpdb;
		$limit = gmdate( 'Y-m-d H:i:s', time() - self::ABANDONED_TTL );
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . self::table() . " WHERE status = 'uploading' AND created_at < %s", $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $rows as $row ) {
			$part = self::part_path( (int) $row->id );
			// A slow upload still receiving chunks is kept.
			if ( ! is_file( $part ) || filemtime( $part ) < time() - self::ABANDONED_TTL ) {
				self::delete( $row );
			}
		}
		// Partial files whose upload no longer exists (drop-off deleted mid-upload, crash).
		foreach ( glob( Dropoff_Files_Storage::tmp_dir() . '/*.part' ) ?: array() as $part ) {
			$row = self::get( (int) basename( $part, '.part' ) );
			if ( ( ! $row || 'uploading' !== $row->status ) && filemtime( $part ) < time() - HOUR_IN_SECONDS ) {
				unlink( $part );
			}
		}
	}

	/**
	 * What the page shows for one of the uploader's own files.
	 */
	public static function payload( object $row, string $page_url ): array {
		return array(
			'id'      => (int) $row->id,
			'name'    => $row->stored_name,
			'ext'     => strtoupper( self::ext( $row->stored_name ) ),
			'size'    => (int) $row->size,
			'date'    => gmdate( 'c', (int) strtotime( $row->created_at . ' UTC' ) ),
			'comment' => $row->comment,
			'thumb'   => in_array( $row->mime, self::PREVIEW_MIMES, true ) ? add_query_arg( 'file', (int) $row->id, $page_url ) : '',
		);
	}
}
