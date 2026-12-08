<?php
/**
 * ZIP archives for the owner: one per uploader ("u{id}") and one of the whole drop-off ("all"),
 * with comments.txt. Served by Apache from a secret folder, never by PHP.
 *
 * ZipArchive is not used, because libzip rewrites the whole
 * archive whenever files are added. This writer only appends: each request (a "step") adds data
 * for a limited time, the admin page sends the next step, and the table of contents is written
 * once everything is in. Store method (no compression), ZIP64 beyond 4 GB, UTF-8 names.
 * A large file is copied in pieces, so even a 2 GB file never makes a step run long.
 *
 * State (post meta per archive): status building | ready, fingerprint of the content, the queue,
 * how far the copy is, and the committed length of the partial file (a request cut mid-piece
 * is cut back to it). Central directory records wait in a JSON file in the web-denied temp folder.
 *
 * Layout: uploads/dropoff-files/{zip key}/{random per archive}/{name}.zip
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Zip {

	const META_PREFIX = '_dropoff_files_zip_';
	const KEY_OPTION  = 'dropoff_files_zip_key';
	const LOCK_PREFIX = 'dropoff_files_zip_lock_';
	const PART_NAME   = 'building.part';
	const BUDGET      = 45;               // Seconds of copying per step; a step stays far under 120 s.
	const PIECE       = 64 * MB_IN_BYTES; // Copied between two time checks and state saves.
	const ZIP64_LIMIT = 0xFFFFFFFF;

	public function register_hooks(): void {
		add_action( 'dropoff_files_changed', array( __CLASS__, 'on_changed' ), 10, 2 );
		add_action( 'dropoff_files_dropoff_deleted', array( __CLASS__, 'delete_all' ) );
	}

	/* ---------------------------------------------------------------------
	 * Content
	 * ------------------------------------------------------------------ */

	/**
	 * Ready files going into an archive, with their uploader's name and general comment,
	 * grouped by uploader. $scope: 'all' or 'u{uploader id}'.
	 *
	 * @return object[]
	 */
	public static function rows( int $dropoff_id, string $scope ): array {
		global $wpdb;
		$files     = Dropoff_Files_Activator::files_table();
		$uploaders = Dropoff_Files_Activator::uploaders_table();
		$only      = 'all' === $scope ? '' : $wpdb->prepare( ' AND f.uploader_id = %d', (int) substr( $scope, 1 ) );
		return $wpdb->get_results( $wpdb->prepare( "SELECT f.*, u.name AS uploader_name, u.comment AS uploader_comment FROM {$files} f JOIN {$uploaders} u ON u.id = f.uploader_id WHERE f.dropoff_id = %d AND f.status = 'ready'{$only} ORDER BY u.name, u.id, f.stored_name", $dropoff_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Any change of files, sizes, comments or names gives another fingerprint. */
	private static function fingerprint( array $rows ): string {
		return md5( implode( "\n", array_map( static fn( $r ) => implode( '|', array( $r->id, $r->stored_name, $r->size, $r->comment, $r->uploader_name, $r->uploader_comment ) ), $rows ) ) );
	}

	/**
	 * Path of each file inside the archive. The drop-off archive has one folder per uploader name;
	 * two uploaders with the same name get "Marie" and "Marie (2)".
	 *
	 * @return array<int, string> file id => path
	 */
	public static function entry_names( array $rows, string $scope ): array {
		$folders = array();
		$used    = array();
		$names   = array();
		foreach ( $rows as $r ) {
			$prefix = '';
			if ( 'all' === $scope ) {
				if ( ! isset( $folders[ $r->uploader_id ] ) ) {
					$base = self::safe_name( (string) $r->uploader_name ) ?: 'Uploader';
					$try  = $base;
					for ( $n = 2; isset( $used[ mb_strtolower( $try ) ] ); $n++ ) {
						$try = $base . ' (' . $n . ')';
					}
					$used[ mb_strtolower( $try ) ] = true;
					$folders[ $r->uploader_id ]    = $try;
				}
				$prefix = $folders[ $r->uploader_id ] . '/';
			}
			$names[ (int) $r->id ] = $prefix . $r->stored_name;
		}
		return $names;
	}

	/** A name usable as a folder on macOS and Windows. */
	private static function safe_name( string $name ): string {
		return trim( (string) preg_replace( '/[\/\\\\:*?"<>|\x00-\x1F]+/', '-', $name ), " .\t" );
	}

	/**
	 * comments.txt: general comments per uploader, then one line per file "filename – name – comment".
	 * UTF-8 with BOM and Windows line endings, so Notepad and TextEdit both show it right.
	 */
	public static function comments_txt( array $rows, string $title ): string {
		$flat    = static fn( string $text ): string => trim( (string) preg_replace( '/\s*\R\s*/u', ' / ', $text ) );
		$general = array();
		$lines   = array();
		foreach ( $rows as $r ) {
			$general[ $r->uploader_id ] = array( $r->uploader_name, $flat( (string) $r->uploader_comment ) );
			$lines[]                    = $r->stored_name . ' – ' . $r->uploader_name . ( '' !== $flat( (string) $r->comment ) ? ' – ' . $flat( (string) $r->comment ) : '' );
		}
		$out = array( $title, '', 'General comments', '' );
		foreach ( $general as [ $name, $comment ] ) {
			$out[] = $name . ': ' . ( '' !== $comment ? $comment : '—' );
		}
		array_push( $out, '', 'Files', '' );
		$out = array_merge( $out, $lines );
		return "\xEF\xBB\xBF" . implode( "\r\n", $out ) . "\r\n";
	}

	/* ---------------------------------------------------------------------
	 * State
	 * ------------------------------------------------------------------ */

	public static function state( int $dropoff_id, string $scope ): array {
		$state = get_post_meta( $dropoff_id, self::META_PREFIX . $scope, true );
		return is_array( $state ) ? $state : array( 'status' => 'none' );
	}

	private static function save( int $dropoff_id, string $scope, array $state ): void {
		update_post_meta( $dropoff_id, self::META_PREFIX . $scope, $state );
	}

	/** Folder of every archive, with a name known only to the admin. */
	public static function root_dir(): string {
		$key = (string) get_option( self::KEY_OPTION, '' );
		if ( ! Dropoff_Files_Storage::is_valid_token( $key ) ) {
			$key = Dropoff_Files_Storage::generate_token();
			update_option( self::KEY_OPTION, $key, false );
		}
		return Dropoff_Files_Storage::base_dir() . '/' . $key;
	}

	/**
	 * Creates the archive root with its rules: download forced, never indexed, never listed.
	 * Only .zip is ever served (rule of the base folder).
	 */
	private static function ensure_root(): bool {
		$root = self::root_dir();
		if ( ! Dropoff_Files_Storage::ensure_dirs() || ! wp_mkdir_p( $root ) ) {
			return false;
		}
		$rules = Dropoff_Files_Storage::HEADER . "Options -Indexes\n<IfModule mod_headers.c>\n\tHeader set Content-Disposition attachment\n\tHeader set X-Robots-Tag \"noindex, nofollow\"\n</IfModule>\n";
		if ( ! is_file( $root . '/.htaccess' ) || file_get_contents( $root . '/.htaccess' ) !== $rules ) {
			file_put_contents( $root . '/.htaccess', $rules, LOCK_EX );
		}
		if ( ! is_file( $root . '/index.html' ) ) {
			file_put_contents( $root . '/index.html', '' );
		}
		return true;
	}

	private static function dir_of( array $state ): string {
		return self::root_dir() . '/' . $state['dir'];
	}

	private static function sidecar( int $dropoff_id, string $scope ): string {
		return Dropoff_Files_Storage::tmp_dir() . '/zip-' . $dropoff_id . '-' . $scope . '.json';
	}

	/** Ready, still on disk, and still matching the content. */
	public static function is_ready( int $dropoff_id, string $scope, ?array $rows = null ): bool {
		$state = self::state( $dropoff_id, $scope );
		return 'ready' === $state['status']
			&& is_file( self::dir_of( $state ) . '/' . $state['name'] )
			&& $state['fp'] === self::fingerprint( $rows ?? self::rows( $dropoff_id, $scope ) );
	}

	/**
	 * What the admin screen shows.
	 */
	public static function summary( int $dropoff_id, string $scope ): array {
		$rows  = self::rows( $dropoff_id, $scope );
		$state = self::state( $dropoff_id, $scope );
		$ready = self::is_ready( $dropoff_id, $scope, $rows );
		$total = array_sum( array_map( static fn( $r ) => (int) $r->size, $rows ) );
		$done  = 'building' === $state['status'] ? (int) $state['bytes'] : 0;
		return array(
			'status'  => $ready ? 'ready' : ( 'building' === $state['status'] ? 'building' : 'none' ),
			'files'   => count( $rows ),
			'percent' => $ready ? 100 : ( $total ? min( 99, (int) floor( 100 * $done / $total ) ) : 0 ),
			'size'    => $ready ? size_format( (int) $state['size'], 1 ) : '',
			'url'     => $ready ? self::url( $state ) : '',
			'name'    => $ready ? $state['name'] : '',
		);
	}

	private static function url( array $state ): string {
		return Dropoff_Files_Storage::base_url() . '/' . basename( self::root_dir() ) . '/' . $state['dir'] . '/' . rawurlencode( $state['name'] );
	}

	/**
	 * Deletes an archive (finished or not) and its state. It is rebuilt on demand.
	 */
	public static function invalidate( int $dropoff_id, string $scope ): void {
		$state = self::state( $dropoff_id, $scope );
		if ( ! empty( $state['dir'] ) && Dropoff_Files_Storage::is_valid_token( $state['dir'] ) ) {
			Dropoff_Files_Storage::delete_tree( self::dir_of( $state ) );
		}
		if ( is_file( self::sidecar( $dropoff_id, $scope ) ) ) {
			unlink( self::sidecar( $dropoff_id, $scope ) );
		}
		delete_post_meta( $dropoff_id, self::META_PREFIX . $scope );
		delete_transient( Dropoff_Files_Storage::DISK_USAGE_TRANSIENT );
	}

	/** A file, comment or name of this uploader changed: both archives containing it go. */
	public static function on_changed( int $dropoff_id, int $uploader_id ): void {
		self::invalidate( $dropoff_id, 'all' );
		self::invalidate( $dropoff_id, 'u' . $uploader_id );
	}

	public static function delete_all( int $dropoff_id ): void {
		foreach ( array_keys( get_post_meta( $dropoff_id ) ) as $key ) {
			if ( str_starts_with( $key, self::META_PREFIX ) ) {
				self::invalidate( $dropoff_id, substr( $key, strlen( self::META_PREFIX ) ) );
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Building
	 * ------------------------------------------------------------------ */

	/**
	 * Adds data for at most $budget seconds. One builder per archive at a time (a lock);
	 * another caller just gets the current state with busy = true.
	 */
	public static function step( int $dropoff_id, string $scope, float $budget = self::BUDGET, int $piece = self::PIECE ): array {
		$rows = self::rows( $dropoff_id, $scope );
		if ( ! $rows || self::is_ready( $dropoff_id, $scope, $rows ) ) {
			return self::summary( $dropoff_id, $scope ) + array( 'busy' => false );
		}
		if ( ! self::lock( $dropoff_id, $scope, $budget ) ) {
			return self::summary( $dropoff_id, $scope ) + array( 'busy' => true );
		}
		$started = microtime( true );
		try {
			$state = self::state( $dropoff_id, $scope );
			$fp    = self::fingerprint( $rows );
			if ( 'building' !== $state['status'] || $state['fp'] !== $fp || ! is_file( self::dir_of( $state ) . '/' . self::PART_NAME ) ) {
				$state = self::start( $dropoff_id, $scope, $rows, $fp );
			}
			if ( $state ) {
				self::append( $dropoff_id, $scope, $state, $rows, $started, $budget, $piece );
			}
		} finally {
			self::unlock( $dropoff_id, $scope );
		}
		return self::summary( $dropoff_id, $scope ) + array( 'busy' => false );
	}

	private static function start( int $dropoff_id, string $scope, array $rows, string $fp ): ?array {
		self::invalidate( $dropoff_id, $scope );
		$dir = Dropoff_Files_Storage::generate_token();
		if ( ! self::ensure_root() || ! wp_mkdir_p( self::root_dir() . '/' . $dir ) ) {
			return null;
		}
		file_put_contents( self::root_dir() . '/' . $dir . '/' . self::PART_NAME, '' );
		file_put_contents( self::sidecar( $dropoff_id, $scope ), '[]' );
		$state = array(
			'status'  => 'building',
			'fp'      => $fp,
			'dir'     => $dir,
			'name'    => self::archive_name( $dropoff_id, $scope, $rows ),
			'queue'   => array_merge( array( 0 ), array_map( static fn( $r ) => (int) $r->id, $rows ) ), // 0: comments.txt.
			'done'    => 0,
			'bytes'   => 0,    // Committed length of the partial file.
			'pending' => null, // Entry whose header is written and whose data is being copied.
			'size'    => 0,
		);
		self::save( $dropoff_id, $scope, $state );
		return $state;
	}

	/**
	 * "Shooting-Paris_2026-11-11.zip", "Shooting-Paris_Marie_2026-11-11.zip".
	 */
	private static function archive_name( int $dropoff_id, string $scope, array $rows ): string {
		$slug  = static fn( string $s ): string => trim( (string) preg_replace( '/[^A-Za-z0-9]+/', '-', remove_accents( $s ) ), '-' );
		$parts = array( $slug( Dropoff_Files_Post_Type::title( $dropoff_id ) ) ?: 'Drop-off' );
		if ( 'all' !== $scope ) {
			$parts[] = $slug( (string) $rows[0]->uploader_name ) ?: 'Uploader';
		}
		$parts[] = wp_date( 'Y-m-d' );
		return implode( '_', $parts ) . '.zip';
	}

	private static function append( int $dropoff_id, string $scope, array $state, array $rows, float $started, float $budget, int $piece ): void {
		$dir     = self::dir_of( $state );
		$part    = $dir . '/' . self::PART_NAME;
		$entries = json_decode( (string) file_get_contents( self::sidecar( $dropoff_id, $scope ) ), true );
		$entries = is_array( $entries ) ? $entries : array();
		$by_id   = array();
		foreach ( $rows as $r ) {
			$by_id[ (int) $r->id ] = $r;
		}
		$names = self::entry_names( $rows, $scope );

		$out = fopen( $part, 'c+b' );
		if ( ! $out ) {
			return;
		}
		// A request cut in the middle of a piece leaves bytes after the committed length: drop them.
		ftruncate( $out, (int) $state['bytes'] );
		fseek( $out, (int) $state['bytes'] );

		$total = count( $state['queue'] );
		while ( $state['done'] < $total && microtime( true ) - $started < $budget ) {
			$id = (int) $state['queue'][ $state['done'] ];

			if ( 0 === $id ) {
				$text  = self::comments_txt( $rows, Dropoff_Files_Post_Type::title( $dropoff_id ) );
				$entry = self::write_header( $out, 'comments.txt', strlen( $text ), hash( 'crc32b', $text ), (int) $state['bytes'], time() );
				if ( ! $entry || fwrite( $out, $text ) !== strlen( $text ) ) {
					break;
				}
				$entries[]      = $entry;
				$state['bytes'] = $entry['data'] + strlen( $text );
				++$state['done'];
				self::commit( $dropoff_id, $scope, $state, $entries, $out );
				continue;
			}

			$row = $by_id[ $id ];
			$src = Dropoff_Files_Files::abs_path( $row );
			if ( ! is_file( $src ) ) {
				++$state['done']; // Missing on disk (removed by hand): left out rather than stalling the build.
				continue;
			}
			if ( null === $state['pending'] ) {
				// Files uploaded before 0.4 have no CRC yet: computed once, then stored.
				$crc = (string) $row->crc32;
				if ( 8 !== strlen( $crc ) ) {
					$crc = (string) hash_file( 'crc32b', $src );
					Dropoff_Files_Files::update( $id, array( 'crc32' => $crc ) );
				}
				$entry = self::write_header( $out, $names[ $id ], (int) filesize( $src ), $crc, (int) $state['bytes'], (int) strtotime( $row->created_at . ' UTC' ) );
				if ( ! $entry ) {
					break; // Disk full: stop, the next step retries.
				}
				$entry['copied']  = 0;
				$state['pending'] = $entry;
				$state['bytes']   = $entry['data'];
				self::commit( $dropoff_id, $scope, $state, $entries, $out );
			}

			// Copy the data in pieces, saving progress after each one.
			$entry = $state['pending'];
			$in    = fopen( $src, 'rb' );
			if ( ! $in ) {
				break;
			}
			while ( $entry['copied'] < $entry['size'] && microtime( true ) - $started < $budget ) {
				$length = min( $piece, $entry['size'] - $entry['copied'] );
				$copied = stream_copy_to_stream( $in, $out, $length, $entry['copied'] );
				if ( $copied !== $length ) {
					break 2; // Disk full: the next step cuts back to the committed length and retries.
				}
				$entry['copied'] += $copied;
				$state['pending'] = $entry;
				$state['bytes']   = $entry['data'] + $entry['copied'];
				self::commit( $dropoff_id, $scope, $state, $entries, $out );
			}
			fclose( $in );
			if ( $entry['copied'] < $entry['size'] ) {
				break; // Out of time mid-file: the next step continues from here.
			}
			unset( $entry['copied'] );
			$entries[]        = $entry;
			$state['pending'] = null;
			++$state['done'];
			self::commit( $dropoff_id, $scope, $state, $entries, $out );
		}

		if ( $state['done'] >= $total ) {
			$state['size'] = self::write_central_directory( $out, $entries, (int) $state['bytes'] );
			fclose( $out );
			rename( $part, $dir . '/' . $state['name'] );
			unlink( self::sidecar( $dropoff_id, $scope ) );
			$state['status'] = 'ready';
			$state['queue']  = array();
			self::save( $dropoff_id, $scope, $state );
			delete_transient( Dropoff_Files_Storage::DISK_USAGE_TRANSIENT );
			return;
		}
		fclose( $out );
	}

	/** Flushes the archive, then records how far it is valid. */
	private static function commit( int $dropoff_id, string $scope, array $state, array $entries, $out ): void {
		fflush( $out );
		file_put_contents( self::sidecar( $dropoff_id, $scope ), wp_json_encode( $entries ) );
		self::save( $dropoff_id, $scope, $state );
	}

	/**
	 * Local file header. Returns the central directory record (with 'data': where the data starts),
	 * or null on failure.
	 */
	private static function write_header( $out, string $name, int $size, string $crc, int $offset, int $mtime ): ?array {
		if ( 8 !== strlen( $crc ) ) {
			return null;
		}
		$crc            = (int) hexdec( $crc );
		[ $time, $date ] = self::dos_time( $mtime );
		$zip64          = $size >= self::ZIP64_LIMIT;
		$extra          = $zip64 ? pack( 'vvPP', 0x0001, 16, $size, $size ) : '';
		$header         = pack( 'VvvvvvVVVvv', 0x04034b50, $zip64 ? 45 : 20, 0x0800, 0, $time, $date, $crc, $zip64 ? self::ZIP64_LIMIT : $size, $zip64 ? self::ZIP64_LIMIT : $size, strlen( $name ), strlen( $extra ) ) . $name . $extra;
		if ( fwrite( $out, $header ) !== strlen( $header ) ) {
			return null;
		}
		return array(
			'name'   => $name,
			'crc'    => $crc,
			'size'   => $size,
			'offset' => $offset,
			'time'   => $time,
			'date'   => $date,
			'data'   => $offset + strlen( $header ),
		);
	}

	/**
	 * Central directory and end records (ZIP64 versions when sizes or offsets need them).
	 * Returns the final archive size.
	 */
	private static function write_central_directory( $out, array $entries, int $cd_offset ): int {
		$cd = '';
		foreach ( $entries as $e ) {
			$extra_fields = '';
			if ( $e['size'] >= self::ZIP64_LIMIT ) {
				$extra_fields .= pack( 'PP', $e['size'], $e['size'] );
			}
			if ( $e['offset'] >= self::ZIP64_LIMIT ) {
				$extra_fields .= pack( 'P', $e['offset'] );
			}
			$extra = '' !== $extra_fields ? pack( 'vv', 0x0001, strlen( $extra_fields ) ) . $extra_fields : '';
			$big   = '' !== $extra;

			$cd .= pack(
				'VvvvvvvVVVvvvvvVV',
				0x02014b50,
				( 3 << 8 ) | 45,                // Made by: Unix, ZIP spec 4.5.
				$big ? 45 : 20,                 // Version needed to extract.
				0x0800,                         // UTF-8 file name.
				0,                              // Stored, no compression.
				$e['time'],
				$e['date'],
				$e['crc'],
				$e['size'] >= self::ZIP64_LIMIT ? self::ZIP64_LIMIT : $e['size'],
				$e['size'] >= self::ZIP64_LIMIT ? self::ZIP64_LIMIT : $e['size'],
				strlen( $e['name'] ),
				strlen( $extra ),
				0,                              // Comment length.
				0,                              // Disk number.
				0,                              // Internal attributes.
				0100644 << 16,                  // External attributes: regular file, rw-r--r--.
				$e['offset'] >= self::ZIP64_LIMIT ? self::ZIP64_LIMIT : $e['offset']
			) . $e['name'] . $extra;
		}

		$count   = count( $entries );
		$cd_size = strlen( $cd );
		$end     = '';
		if ( $count >= 0xFFFF || $cd_offset >= self::ZIP64_LIMIT || $cd_size >= self::ZIP64_LIMIT ) {
			$z64_offset = $cd_offset + $cd_size;
			$end       .= pack( 'VPvvVVPPPP', 0x06064b50, 44, ( 3 << 8 ) | 45, 45, 0, 0, $count, $count, $cd_size, $cd_offset );
			$end       .= pack( 'VVPV', 0x07064b50, 0, $z64_offset, 1 );
		}
		$end .= pack( 'VvvvvVVv', 0x06054b50, 0, 0, min( $count, 0xFFFF ), min( $count, 0xFFFF ), min( $cd_size, self::ZIP64_LIMIT ), min( $cd_offset, self::ZIP64_LIMIT ), 0 );

		fwrite( $out, $cd . $end );
		fflush( $out );
		return $cd_offset + $cd_size + strlen( $end );
	}

	/**
	 * @return array{0: int, 1: int} MS-DOS time and date.
	 */
	private static function dos_time( int $timestamp ): array {
		$d = getdate( max( $timestamp, mktime( 0, 0, 0, 1, 1, 1980 ) ) );
		return array(
			( $d['hours'] << 11 ) | ( $d['minutes'] << 5 ) | intdiv( $d['seconds'], 2 ),
			( ( $d['year'] - 1980 ) << 9 ) | ( $d['mon'] << 5 ) | $d['mday'],
		);
	}

	/* ---------------------------------------------------------------------
	 * Lock: one builder per archive. add_option() is atomic (unique option name).
	 * ------------------------------------------------------------------ */

	private static function lock( int $dropoff_id, string $scope, float $budget ): bool {
		$name  = self::LOCK_PREFIX . $dropoff_id . '_' . $scope;
		$until = time() + (int) ceil( $budget ) + 60;
		if ( add_option( $name, $until, '', false ) ) {
			return true;
		}
		// A lock left by a request that died (timeout) expires.
		if ( (int) get_option( $name ) < time() ) {
			delete_option( $name );
			return add_option( $name, $until, '', false );
		}
		return false;
	}

	private static function unlock( int $dropoff_id, string $scope ): void {
		delete_option( self::LOCK_PREFIX . $dropoff_id . '_' . $scope );
	}
}
