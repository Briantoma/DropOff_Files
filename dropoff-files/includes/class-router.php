<?php
/**
 * Public page at /dropoff/{token}/: 404s, headers, password, name, personal link.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Router {

	const QUERY_VAR       = 'dropoff_files_token';
	const REWRITE_VERSION = '1';

	const PASSWORD_COOKIE_DAYS = 30;
	const ATTEMPT_WINDOW       = 10 * MINUTE_IN_SECONDS;
	const MAX_PASSWORD         = 5;  // Per visitor and 10 minutes.
	const MAX_DROPOFF_PASSWORD = 50; // Per drop-off and hour, all visitors together.
	const MAX_KEYS             = 20; // Personal links opened, per visitor and 10 minutes.
	const MAX_NAMES            = 30; // Name changes, per visitor and 10 minutes.

	public function register_hooks(): void {
		add_action( 'init', array( __CLASS__, 'add_rules' ) );
		add_action( 'init', array( __CLASS__, 'maybe_flush' ), 99 );
		add_filter( 'query_vars', array( $this, 'query_vars' ) );
		add_filter( 'redirect_canonical', array( $this, 'no_canonical_redirect' ) );
		add_action( 'template_redirect', array( $this, 'serve' ), 0 );
		// WordPress's own daily cleanup; if it never runs, a few counter rows just stay.
		add_action( 'wp_scheduled_delete', array( __CLASS__, 'purge_counters' ) );
	}

	public static function add_rules(): void {
		// Any segment is caught so that wrong tokens get the plugin's 404, not the theme's.
		add_rewrite_rule( '^' . Dropoff_Files_Post_Type::URL_BASE . '/([^/]+)/?$', 'index.php?' . self::QUERY_VAR . '=$matches[1]', 'top' );
	}

	/**
	 * Updates installed without re-activation still get the rule.
	 */
	public static function maybe_flush(): void {
		if ( get_option( 'dropoff_files_rewrite_version' ) !== self::REWRITE_VERSION ) {
			flush_rewrite_rules( false );
			update_option( 'dropoff_files_rewrite_version', self::REWRITE_VERSION );
		}
	}

	public function query_vars( array $vars ): array {
		$vars[] = self::QUERY_VAR;
		return $vars;
	}

	public function no_canonical_redirect( $redirect ) {
		return get_query_var( self::QUERY_VAR ) ? false : $redirect;
	}

	/* ---------------------------------------------------------------------
	 * Request handling
	 * ------------------------------------------------------------------ */

	public function serve(): void {
		$token = (string) get_query_var( self::QUERY_VAR );
		if ( '' === $token ) {
			return;
		}
		$id = Dropoff_Files_Post_Type::find_by_token( $token );
		if ( ! $id || ! Dropoff_Files_Post_Type::is_open( $id ) ) {
			self::render_not_found();
		}
		self::send_headers();
		// WordPress's own query found no post here and may have set 404 already.
		status_header( 200 );
		$page_url = Dropoff_Files_Post_Type::page_url( $id );

		// Personal link: the key becomes this browser's cookie and leaves the address bar.
		// A wrong key is ignored; the password, if any, is still asked afterwards.
		if ( isset( $_GET['u'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			if ( self::count_attempt( 'key', self::visitor_key( $id ), self::ATTEMPT_WINDOW ) <= self::MAX_KEYS ) {
				Dropoff_Files_Uploaders::adopt( $id, (string) wp_unslash( $_GET['u'] ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
			}
			wp_safe_redirect( $page_url, 303 );
			exit;
		}

		if ( Dropoff_Files_Post_Type::has_password( $id ) && ! self::has_access( $id ) ) {
			if ( Dropoff_Files_Upload::is_request() ) {
				wp_send_json_error( array( 'message' => __( 'Your access has expired. Reload the page and enter the password again.', 'dropoff-files' ) ), 403 );
			}
			self::password_gate( $id );
		}
		if ( Dropoff_Files_Upload::is_request() ) {
			Dropoff_Files_Upload::dispatch( $id );
		}
		if ( isset( $_GET['flake'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			Dropoff_Files_Decoration::serve( $id );
		}
		if ( isset( $_GET['file'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			Dropoff_Files_Upload::serve_file( $id, absint( $_GET['file'] ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}
		Dropoff_Files_Files::maybe_cleanup();

		$error = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && 'name' === ( $_POST['dropoff_files_action'] ?? '' ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			$name = Dropoff_Files_Uploaders::clean_name( (string) wp_unslash( $_POST['dropoff_files_name'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
			if ( self::count_attempt( 'name', self::visitor_key( $id ), self::ATTEMPT_WINDOW ) > self::MAX_NAMES ) {
				$error = __( 'Too many changes. Try again in 10 minutes.', 'dropoff-files' );
			} elseif ( '' === $name ) {
				$error = __( 'Please enter your name.', 'dropoff-files' );
			} else {
				Dropoff_Files_Uploaders::set_name( $id, $name );
				wp_safe_redirect( $page_url, 303 );
				exit;
			}
			status_header( 400 );
		}

		$title    = Dropoff_Files_Post_Type::title( $id );
		$intro    = Dropoff_Files_Post_Type::get( $id, 'intro' );
		$name     = Dropoff_Files_Uploaders::current_name( $id );
		$uploader = Dropoff_Files_Uploaders::current( $id );
		$personal = $uploader ? Dropoff_Files_Uploaders::personal_link( $id, $uploader ) : '';
		$editing  = '' === $name || '' !== $error || isset( $_GET['change'] ); // phpcs:ignore WordPress.Security.NonceVerification
		$data     = self::page_data( $page_url, $name, $uploader, $personal ) + array( 'decoration' => Dropoff_Files_Decoration::page_data( $id, $page_url ) );
		include DROPOFF_FILES_DIR . 'templates/page.php';
		exit;
	}

	/**
	 * Everything the page script needs, embedded in the page as JSON (data, not a script: the CSP allows it).
	 */
	private static function page_data( string $page_url, string $name, ?object $uploader, string $personal ): array {
		return array(
			'url'      => $page_url,
			'hasName'  => '' !== $name,
			'files'    => $uploader ? array_map( static fn( $row ) => Dropoff_Files_Files::payload( $row, $page_url ), Dropoff_Files_Files::for_uploader( (int) $uploader->id ) ) : array(),
			'personal' => $personal,
			'general'  => $uploader ? (string) $uploader->comment : '',
			'types'    => array_map( static fn( $type ) => $type[0], Dropoff_Files_Files::TYPES ),
			'max'      => array(
				'image' => Dropoff_Files_Files::IMAGE_MAX,
				'video' => Dropoff_Files_Files::VIDEO_MAX,
			),
			'i18n'     => array(
				'waiting'      => __( 'Waiting…', 'dropoff-files' ),
				'uploading'    => __( 'Uploading…', 'dropoff-files' ),
				'retrying'     => __( 'Connection problem, retrying…', 'dropoff-files' ),
				'checking'     => __( 'Checking…', 'dropoff-files' ),
				'done'         => __( 'Done', 'dropoff-files' ),
				'failed'       => __( 'Failed', 'dropoff-files' ),
				'cancel'       => __( 'Cancel', 'dropoff-files' ),
				'retry'        => __( 'Retry', 'dropoff-files' ),
				'dismiss'      => __( 'Dismiss', 'dropoff-files' ),
				'delete'       => __( 'Delete', 'dropoff-files' ),
				'saved'        => __( 'Saved', 'dropoff-files' ),
				/* translators: %s: file name */
				'enlarge'      => __( 'Enlarge %s', 'dropoff-files' ),
				'picture'      => __( 'Picture', 'dropoff-files' ),
				'previous'     => __( 'Previous picture', 'dropoff-files' ),
				'next'         => __( 'Next picture', 'dropoff-files' ),
				'close'        => __( 'Close', 'dropoff-files' ),
				'noFiles'      => __( 'No files yet.', 'dropoff-files' ),
				'commentHint'  => __( 'Comment (optional)', 'dropoff-files' ),
				/* translators: %s: file name */
				'confirmDelete' => __( 'Delete %s? This cannot be undone.', 'dropoff-files' ),
				/* translators: %s: size such as 500 MB */
				'tooLarge'     => __( 'Too large: %s maximum for this type.', 'dropoff-files' ),
				'badType'      => __( 'Only JPEG, PNG, HEIC, TIFF, MP4 and MOV files are accepted.', 'dropoff-files' ),
				'empty'        => __( 'The file is empty.', 'dropoff-files' ),
				'gone'         => __( 'This page is no longer available.', 'dropoff-files' ),
				'error'        => __( 'Something went wrong. Try again.', 'dropoff-files' ),
				'leave'        => __( 'Uploads are still running. Leave anyway?', 'dropoff-files' ),
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * Password
	 * ------------------------------------------------------------------ */

	public static function password_cookie( int $id ): string {
		return 'dropoff_files_p_' . $id;
	}

	/**
	 * Cookie value proving the password: derived from its hash, so changing the password
	 * asks everyone for it again.
	 */
	private static function access_value( int $id ): string {
		return substr( hash_hmac( 'sha256', Dropoff_Files_Post_Type::get( $id, 'password_hash' ), wp_salt( 'auth' ) ), 0, 32 );
	}

	private static function has_access( int $id ): bool {
		$cookie = isset( $_COOKIE[ self::password_cookie( $id ) ] ) ? (string) wp_unslash( $_COOKIE[ self::password_cookie( $id ) ] ) : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return '' !== $cookie && hash_equals( self::access_value( $id ), $cookie );
	}

	/**
	 * Password form; on success the cookie is set and the page reloads (POST → redirect → GET).
	 */
	private static function password_gate( int $id ): never {
		$error = '';
		if ( 'POST' === ( $_SERVER['REQUEST_METHOD'] ?? '' ) && isset( $_POST['dropoff_files_password'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification
			// Counted before the check, atomically: parallel requests cannot slip through.
			// Per visitor (10 minutes) and per drop-off (one hour, against guesses from many addresses).
			if ( self::count_attempt( 'pw', self::visitor_key( $id ), self::ATTEMPT_WINDOW ) > self::MAX_PASSWORD ) {
				$error = __( 'Too many attempts. Try again in 10 minutes.', 'dropoff-files' );
			} elseif ( self::count_attempt( 'pwd', 'd' . $id, HOUR_IN_SECONDS ) > self::MAX_DROPOFF_PASSWORD ) {
				$error = __( 'Too many attempts on this page. Try again in an hour.', 'dropoff-files' );
			} elseif ( Dropoff_Files_Post_Type::check_password( $id, (string) wp_unslash( $_POST['dropoff_files_password'] ) ) ) { // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
				Dropoff_Files_Uploaders::set_cookie( self::password_cookie( $id ), self::access_value( $id ), self::PASSWORD_COOKIE_DAYS );
				wp_safe_redirect( Dropoff_Files_Post_Type::page_url( $id ), 303 );
				exit;
			} else {
				$error = __( 'Wrong password.', 'dropoff-files' );
			}
		}
		$title = Dropoff_Files_Post_Type::title( $id );
		status_header( '' === $error ? 200 : 403 );
		include DROPOFF_FILES_DIR . 'templates/password.php';
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Attempt counters (rate limits of the public endpoints)
	 * ------------------------------------------------------------------ */

	const COUNTER_PREFIX = 'dropoff_files_rl_';

	/**
	 * Adds one to a counter for the current time window and returns the new value, in a single
	 * atomic query (an option row per window; old rows are removed by purge_counters()).
	 */
	public static function count_attempt( string $scope, string $subject, int $window ): int {
		global $wpdb;
		$name = self::COUNTER_PREFIX . $scope . '_' . substr( hash( 'sha256', $subject ), 0, 16 ) . '_' . $window . '_' . intdiv( time(), $window );
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off') ON DUPLICATE KEY UPDATE option_value = option_value + 1", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Removes the counters of past time windows.
	 */
	public static function purge_counters(): void {
		global $wpdb;
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::COUNTER_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $name ) {
			$parts  = explode( '_', $name );
			$bucket = (int) array_pop( $parts );
			$window = max( 1, (int) array_pop( $parts ) );
			if ( $bucket < intdiv( time(), $window ) ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			}
		}
	}

	/**
	 * Per-visitor counter subject. The IP is hashed with the site salt, never stored.
	 */
	public static function visitor_key( int $id ): string {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? (string) $_SERVER['REMOTE_ADDR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return hash_hmac( 'sha256', $ip . '|' . $id, wp_salt( 'nonce' ) );
	}

	/* ---------------------------------------------------------------------
	 * Output
	 * ------------------------------------------------------------------ */

	/**
	 * Headers shared by the page, the password form and the 404.
	 */
	private static function send_headers(): void {
		nocache_headers();
		header( 'Cache-Control: private, no-store, max-age=0' );
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'X-Frame-Options: DENY' );
		// Only this site may provide anything: no font, script or image from a third party can load.
		header( "Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'" );
	}

	public static function render_not_found(): never {
		self::send_headers();
		status_header( 404 );
		include DROPOFF_FILES_DIR . 'templates/not-found.php';
		exit;
	}

	public static function asset( string $file ): string {
		return DROPOFF_FILES_URL . 'assets/public/' . $file . '?ver=' . DROPOFF_FILES_VERSION;
	}
}
