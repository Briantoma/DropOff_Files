<?php
/**
 * Public endpoints of the drop-off page (JSON), reached by POST to the page URL with
 * dropoff_files_action. The router calls them only for an open drop-off whose password, if any,
 * this browser has entered. Every file action is limited to this browser's own uploader.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Upload {

	const CHUNK_SIZE     = 8 * MB_IN_BYTES;
	const MAX_CHUNK_SIZE = 16 * MB_IN_BYTES;
	const GENERAL_MAX    = 2000;

	const MAX_INITS = 600; // Uploads started per visitor and hour.
	const MAX_EDITS = 300; // Deletes, cancels and comments per visitor and 10 minutes.

	const ACTIONS = array( 'init', 'chunk', 'status', 'complete', 'cancel', 'delete', 'comment', 'general_comment', 'done' );

	public static function is_request(): bool {
		return 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && in_array( $_POST['dropoff_files_action'] ?? '', self::ACTIONS, true ); // phpcs:ignore WordPress.Security.NonceVerification
	}

	public static function dispatch( int $dropoff_id ): never {
		$action = (string) $_POST['dropoff_files_action']; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		if ( in_array( $action, array( 'cancel', 'delete', 'comment', 'general_comment', 'done' ), true )
			&& Dropoff_Files_Router::count_attempt( 'edit', Dropoff_Files_Router::visitor_key( $dropoff_id ), 10 * MINUTE_IN_SECONDS ) > self::MAX_EDITS ) {
			self::fail( __( 'Too many changes. Try again in 10 minutes.', 'dropoff-files' ), 429 );
		}
		match ( $action ) {
			'init'            => self::init( $dropoff_id ),
			'chunk'           => self::chunk( $dropoff_id ),
			'status'          => self::status( $dropoff_id ),
			'complete'        => self::complete( $dropoff_id ),
			'cancel'          => self::cancel( $dropoff_id ),
			'delete'          => self::delete( $dropoff_id ),
			'comment'         => self::comment( $dropoff_id ),
			'general_comment' => self::general_comment( $dropoff_id ),
			'done'            => self::done( $dropoff_id ),
		};
		exit;
	}

	/**
	 * Starts an upload: checks name, type, size and limits, then reserves the final name.
	 * The uploader is created here, on the first upload.
	 */
	private static function init( int $dropoff_id ): never {
		if ( Dropoff_Files_Router::count_attempt( 'init', Dropoff_Files_Router::visitor_key( $dropoff_id ), HOUR_IN_SECONDS ) > self::MAX_INITS ) {
			self::fail( __( 'Too many uploads started. Try again in an hour.', 'dropoff-files' ), 429 );
		}
		$name = Dropoff_Files_Files::check_name( self::posted( 'name' ) );
		if ( is_wp_error( $name ) ) {
			self::fail( $name->get_error_message(), 415 );
		}
		$uploader = Dropoff_Files_Uploaders::current_or_create( $dropoff_id );
		if ( ! $uploader ) {
			self::fail( __( 'Enter your name before uploading.', 'dropoff-files' ) );
		}
		if ( ! Dropoff_Files_Storage::ensure_dirs() || ! wp_mkdir_p( Dropoff_Files_Files::uploader_dir( $dropoff_id, (int) $uploader->id ) ) ) {
			self::fail( __( 'The server could not store the file. Please tell the person who invited you.', 'dropoff-files' ), 500 );
		}
		$row = Dropoff_Files_Files::reserve( $dropoff_id, $uploader, $name, (int) self::posted( 'size' ) );
		if ( is_wp_error( $row ) ) {
			self::fail( $row->get_error_message(), 'db' === $row->get_error_code() || 'busy' === $row->get_error_code() ? 503 : 413 );
		}
		if ( false === file_put_contents( Dropoff_Files_Files::part_path( (int) $row->id ), '' ) ) {
			Dropoff_Files_Files::delete( $row );
			self::fail( __( 'The server could not store the file. Please tell the person who invited you.', 'dropoff-files' ), 500 );
		}
		wp_send_json_success(
			array(
				'id'        => (int) $row->id,
				'name'      => $row->stored_name,
				'chunkSize' => self::CHUNK_SIZE,
				'personal'  => Dropoff_Files_Uploaders::personal_link( $dropoff_id, $uploader ),
			)
		);
	}

	/**
	 * Appends one chunk. The browser sends the offset it believes is next; on a mismatch the server
	 * answers 409 with the real offset and the browser resumes from there. A lock keeps a retried
	 * chunk from being written while the first attempt is still running.
	 */
	private static function chunk( int $dropoff_id ): never {
		ignore_user_abort( true );
		$row    = self::own_row( $dropoff_id, 'uploading' );
		$offset = (int) self::posted( 'offset', '-1' );
		$chunk  = $_FILES['chunk'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( ! is_array( $chunk ) || UPLOAD_ERR_OK !== ( $chunk['error'] ?? UPLOAD_ERR_NO_FILE ) || ! is_uploaded_file( $chunk['tmp_name'] ) ) {
			self::fail( __( 'A part of the file did not reach the server.', 'dropoff-files' ) );
		}
		$length = (int) $chunk['size'];
		if ( $length <= 0 || $length > self::MAX_CHUNK_SIZE || $offset < 0 || $offset + $length > (int) $row->size ) {
			self::fail( __( 'Invalid part of the file.', 'dropoff-files' ) );
		}

		$part = Dropoff_Files_Files::part_path( (int) $row->id );
		$out  = is_file( $part ) ? fopen( $part, 'c' ) : false;
		if ( ! $out ) {
			self::fail( __( 'This upload has expired. Start it again.', 'dropoff-files' ), 410 );
		}
		if ( ! flock( $out, LOCK_EX | LOCK_NB ) ) {
			fclose( $out );
			self::fail( __( 'The previous part is still being written.', 'dropoff-files' ), 409, array( 'busy' => true ) );
		}
		clearstatcache( true, $part );
		$current = (int) filesize( $part );
		if ( $current !== $offset ) {
			flock( $out, LOCK_UN );
			fclose( $out );
			self::fail( __( 'Out of sequence part.', 'dropoff-files' ), 409, array( 'offset' => $current ) );
		}

		$in = fopen( $chunk['tmp_name'], 'rb' );
		fseek( $out, $offset );
		$written = $in ? stream_copy_to_stream( $in, $out ) : false;
		fflush( $out );
		if ( $in ) {
			fclose( $in );
		}
		if ( $written !== $length ) {
			// Roll back a partial write so the next attempt starts from a clean offset.
			ftruncate( $out, $offset );
			flock( $out, LOCK_UN );
			fclose( $out );
			self::fail( __( 'The server could not write the file (disk full?).', 'dropoff-files' ), 500, array( 'offset' => $offset ) );
		}
		flock( $out, LOCK_UN );
		fclose( $out );
		wp_send_json_success( array( 'offset' => $offset + $length ) );
	}

	/** Bytes received so far, used to resume after a failure. */
	private static function status( int $dropoff_id ): never {
		$row  = self::own_row( $dropoff_id, 'uploading' );
		$part = Dropoff_Files_Files::part_path( (int) $row->id );
		if ( ! is_file( $part ) ) {
			self::fail( __( 'This upload has expired. Start it again.', 'dropoff-files' ), 410 );
		}
		clearstatcache( true, $part );
		wp_send_json_success( array( 'offset' => (int) filesize( $part ) ) );
	}

	/**
	 * Checks the assembled file's size and real type, then moves it (no copy) into the uploader's folder.
	 */
	private static function complete( int $dropoff_id ): never {
		$row  = self::own_row( $dropoff_id, 'uploading' );
		$part = Dropoff_Files_Files::part_path( (int) $row->id );
		clearstatcache( true, $part );
		$received = is_file( $part ) ? (int) filesize( $part ) : -1;
		if ( $received !== (int) $row->size ) {
			self::fail( __( 'The file is incomplete.', 'dropoff-files' ), 409, array( 'offset' => max( 0, $received ) ) );
		}
		$mime = Dropoff_Files_Files::detect( $part, $row->stored_name );
		if ( is_wp_error( $mime ) ) {
			Dropoff_Files_Files::delete( $row );
			self::fail( $mime->get_error_message(), 415 );
		}
		// Needed by the ZIPs; read once here (about 20-40 s for 2 GB) so ZIP steps never have to.
		$crc  = (string) hash_file( 'crc32b', $part );
		$dest = Dropoff_Files_Files::abs_path( $row );
		// Never overwrite: the name is reserved in the database, so a file there means something is off.
		if ( file_exists( $dest ) || ! wp_mkdir_p( dirname( $dest ) ) || ! rename( $part, $dest ) ) {
			self::fail( __( 'The server could not store the file. Please tell the person who invited you.', 'dropoff-files' ), 500 );
		}
		chmod( $dest, 0644 );
		Dropoff_Files_Files::update( (int) $row->id, array( 'status' => 'ready', 'mime' => $mime, 'crc32' => $crc ) );
		delete_transient( Dropoff_Files_Storage::DISK_USAGE_TRANSIENT );

		/** Fires when a file is fully uploaded (owner email, phase 5). */
		do_action( 'dropoff_files_uploaded', $dropoff_id, (int) $row->uploader_id, (int) $row->id );
		self::changed( $dropoff_id, (int) $row->uploader_id );

		wp_send_json_success( array( 'file' => Dropoff_Files_Files::payload( Dropoff_Files_Files::get( (int) $row->id ), Dropoff_Files_Post_Type::page_url( $dropoff_id ) ) ) );
	}

	/** Stops an unfinished upload and frees its space. */
	private static function cancel( int $dropoff_id ): never {
		Dropoff_Files_Files::delete( self::own_row( $dropoff_id, 'uploading' ) );
		wp_send_json_success();
	}

	private static function delete( int $dropoff_id ): never {
		$row = self::own_row( $dropoff_id, 'ready' );
		Dropoff_Files_Files::delete( $row );
		self::changed( $dropoff_id, (int) $row->uploader_id );
		wp_send_json_success();
	}

	private static function comment( int $dropoff_id ): never {
		$row  = self::own_row( $dropoff_id, 'ready' );
		$text = mb_substr( sanitize_textarea_field( self::posted( 'comment' ) ), 0, Dropoff_Files_Files::COMMENT_MAX );
		Dropoff_Files_Files::update( (int) $row->id, array( 'comment' => $text ) );
		self::changed( $dropoff_id, (int) $row->uploader_id );
		wp_send_json_success( array( 'comment' => $text ) );
	}

	/** One comment per uploader for the whole drop-off. */
	private static function general_comment( int $dropoff_id ): never {
		$uploader = Dropoff_Files_Uploaders::current( $dropoff_id );
		if ( ! $uploader ) {
			self::fail( __( 'Upload a file first.', 'dropoff-files' ), 403 );
		}
		global $wpdb;
		$text = mb_substr( sanitize_textarea_field( self::posted( 'comment' ) ), 0, self::GENERAL_MAX );
		$wpdb->update( Dropoff_Files_Activator::uploaders_table(), array( 'comment' => $text, 'updated_at' => current_time( 'mysql', true ) ), array( 'id' => (int) $uploader->id ) );
		self::changed( $dropoff_id, (int) $uploader->id );
		wp_send_json_success( array( 'comment' => $text ) );
	}

	/**
	 * The page's queue is empty: the end of a batch, time to tell the owner (at most hourly).
	 */
	private static function done( int $dropoff_id ): never {
		$uploader = Dropoff_Files_Uploaders::current( $dropoff_id );
		wp_send_json_success( array( 'sent' => $uploader && Dropoff_Files_Notify::maybe_send( (int) $uploader->id ) ) );
	}

	/**
	 * Sends one of this browser's own JPEG or PNG files, for its thumbnail. Anything else: 404.
	 */
	public static function serve_file( int $dropoff_id, int $file_id ): never {
		$uploader = Dropoff_Files_Uploaders::current( $dropoff_id );
		$row      = Dropoff_Files_Files::get( $file_id );
		$path     = $row ? Dropoff_Files_Files::abs_path( $row ) : '';
		if ( ! $uploader || ! $row || (int) $row->uploader_id !== (int) $uploader->id || (int) $row->dropoff_id !== $dropoff_id
			|| 'ready' !== $row->status || ! in_array( $row->mime, Dropoff_Files_Files::PREVIEW_MIMES, true ) || ! is_file( $path ) ) {
			Dropoff_Files_Router::render_not_found();
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		header_remove( 'Content-Security-Policy' );
		header( 'Content-Type: ' . $row->mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Cache-Control: private, max-age=86400' );
		header_remove( 'Pragma' );
		header_remove( 'Expires' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		readfile( $path );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Helpers
	 * ------------------------------------------------------------------ */

	/**
	 * Fires when an uploader's files or comments change (ZIPs are invalidated from phase 4).
	 */
	public static function changed( int $dropoff_id, int $uploader_id ): void {
		do_action( 'dropoff_files_changed', $dropoff_id, $uploader_id );
	}

	/**
	 * The posted file row, after checking it belongs to this browser's uploader on this drop-off.
	 */
	private static function own_row( int $dropoff_id, string $status ): object {
		$uploader = Dropoff_Files_Uploaders::current( $dropoff_id );
		$row      = Dropoff_Files_Files::get( (int) self::posted( 'id' ) );
		if ( ! $uploader || ! $row || (int) $row->uploader_id !== (int) $uploader->id || (int) $row->dropoff_id !== $dropoff_id ) {
			self::fail( __( 'Unknown file.', 'dropoff-files' ), 404 );
		}
		if ( $status !== $row->status ) {
			self::fail( 'uploading' === $status ? __( 'This upload has expired. Start it again.', 'dropoff-files' ) : __( 'Unknown file.', 'dropoff-files' ), 'uploading' === $status ? 410 : 404 );
		}
		return $row;
	}

	private static function posted( string $key, string $default = '' ): string {
		return isset( $_POST[ $key ] ) ? (string) wp_unslash( $_POST[ $key ] ) : $default; // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
	}

	private static function fail( string $message, int $status = 400, array $extra = array() ): never {
		wp_send_json_error( array( 'message' => $message ) + $extra, $status );
	}
}
