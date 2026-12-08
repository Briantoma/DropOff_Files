<?php
/**
 * Updates from the GitHub releases of the plugin's repository.
 *
 * Each version is published as a release (tag vX.Y) with DropOff_Files_vX.Y.zip attached
 * (bin/release.sh). WordPress then shows "Update now" on the Plugins screen, and installs it by
 * itself when auto-updates are on for the plugin. The repository is public; for a private fork,
 * requests carry a read-only token, saved in Settings and never shown again.
 *
 * The download is made in two steps: GitHub answers the asset request with a redirect to a
 * signed address, which must be fetched without the token (the storage refuses two kinds of
 * authorisation at once).
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Updater {

	const OPTION    = 'dropoff_files_updates';
	const CACHE     = 'dropoff_files_latest_release';
	const CACHE_TTL = 6 * HOUR_IN_SECONDS;
	const BASENAME  = 'dropoff-files/dropoff-files.php';
	const SLUG      = 'dropoff-files';
	const API       = 'https://api.github.com/repos/';
	const DEFAULT_REPO = 'Briantoma/DropOff_Files';

	public function register_hooks(): void {
		add_filter( 'pre_set_site_transient_update_plugins', array( $this, 'inject' ) );
		add_filter( 'plugins_api', array( $this, 'details' ), 10, 3 );
		add_filter( 'upgrader_pre_download', array( $this, 'download' ), 10, 3 );
		add_action( 'admin_post_dropoff_files_updates', array( $this, 'save' ) );
		add_action( 'admin_post_dropoff_files_check_updates', array( $this, 'check_now' ) );
		add_action( 'admin_post_dropoff_files_update_now', array( $this, 'update_now' ) );
		add_action( 'admin_notices', array( $this, 'update_notice' ) );
	}

	/** @return array{repo: string, token: string, error: string, checked: int} */
	public static function settings(): array {
		$saved = get_option( self::OPTION, array() );
		$saved = is_array( $saved ) ? $saved : array();
		return array(
			'repo'    => (string) ( $saved['repo'] ?? self::DEFAULT_REPO ),
			'token'   => (string) ( $saved['token'] ?? '' ),
			'error'   => (string) ( $saved['error'] ?? '' ),
			'checked' => (int) ( $saved['checked'] ?? 0 ),
		);
	}

	private static function store( array $changes ): void {
		update_option( self::OPTION, array_merge( self::settings(), $changes ), false );
	}

	private static function headers( string $accept = 'application/vnd.github+json' ): array {
		$headers = array(
			'Accept'               => $accept,
			'User-Agent'           => 'DropOff-Files-Updater',
			'X-GitHub-Api-Version' => '2022-11-28',
		);
		$token = self::settings()['token'];
		if ( '' !== $token ) {
			$headers['Authorization'] = 'Bearer ' . $token;
		}
		return $headers;
	}

	/**
	 * The latest release: version, zip asset (API address), notes, page. Cached for 6 hours;
	 * null when there is none or GitHub cannot be reached (the reason is kept for Settings).
	 *
	 * @return array{version: string, asset: string, notes: string, url: string, date: string}|null
	 */
	public static function latest( bool $fresh = false ): ?array {
		$cached = get_site_transient( self::CACHE );
		if ( ! $fresh && is_array( $cached ) ) {
			return $cached['version'] ? $cached : null;
		}
		$repo = self::settings()['repo'];
		$res  = wp_remote_get( self::API . $repo . '/releases/latest', array( 'timeout' => 15, 'headers' => self::headers() ) );
		$code = is_wp_error( $res ) ? 0 : (int) wp_remote_retrieve_response_code( $res );
		$body = 200 === $code ? json_decode( (string) wp_remote_retrieve_body( $res ), true ) : null;
		$out  = array( 'version' => '', 'asset' => '', 'notes' => '', 'url' => '', 'date' => '' );
		$error = '';
		if ( is_wp_error( $res ) ) {
			$error = $res->get_error_message();
		} elseif ( 200 !== $code ) {
			/* translators: %d: HTTP status */
			$error = 404 === $code ? __( 'No release found (or the token cannot read this repository).', 'dropoff-files' ) : sprintf( __( 'GitHub answered %d.', 'dropoff-files' ), $code );
		} elseif ( is_array( $body ) ) {
			foreach ( (array) ( $body['assets'] ?? array() ) as $asset ) {
				if ( preg_match( '/^DropOff_Files_v[\d.]+\.zip$/', (string) ( $asset['name'] ?? '' ) ) ) {
					$out['asset'] = (string) $asset['url'];
				}
			}
			$out['version'] = ltrim( (string) ( $body['tag_name'] ?? '' ), 'vV' );
			$out['notes']   = (string) ( $body['body'] ?? '' );
			$out['url']     = (string) ( $body['html_url'] ?? '' );
			$out['date']    = (string) ( $body['published_at'] ?? '' );
			if ( '' === $out['asset'] ) {
				$error = __( 'The latest release has no DropOff_Files_vX.Y.zip attached.', 'dropoff-files' );
				$out['version'] = '';
			}
		}
		self::store( array( 'error' => $error, 'checked' => time() ) );
		set_site_transient( self::CACHE, $out, '' === $error ? self::CACHE_TTL : HOUR_IN_SECONDS );
		return $out['version'] ? $out : null;
	}

	/**
	 * WordPress's list of plugin updates: this plugin's newer release, if any. The plugin is
	 * always listed (as up to date otherwise), so its "Enable auto-updates" link shows.
	 */
	public function inject( $transient ) {
		if ( ! is_object( $transient ) ) {
			return $transient;
		}
		$latest = self::latest();
		$item   = (object) array(
			'id'           => self::SLUG,
			'slug'         => self::SLUG,
			'plugin'       => self::BASENAME,
			'new_version'  => $latest ? $latest['version'] : DROPOFF_FILES_VERSION,
			'url'          => $latest ? $latest['url'] : '',
			'package'      => $latest ? $latest['asset'] : '',
			'requires_php' => '8.2',
		);
		if ( $latest && version_compare( $latest['version'], DROPOFF_FILES_VERSION, '>' ) ) {
			$transient->response[ self::BASENAME ] = $item;
			unset( $transient->no_update[ self::BASENAME ] );
		} else {
			$transient->no_update[ self::BASENAME ] = $item;
			unset( $transient->response[ self::BASENAME ] );
		}
		return $transient;
	}

	/**
	 * "View details" on the Plugins screen: the release notes.
	 */
	public function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || self::SLUG !== ( $args->slug ?? '' ) ) {
			return $result;
		}
		$latest = self::latest();
		return (object) array(
			'name'          => 'DropOff Files',
			'slug'          => self::SLUG,
			'version'       => $latest ? $latest['version'] : DROPOFF_FILES_VERSION,
			'requires_php'  => '8.2',
			'last_updated'  => $latest ? $latest['date'] : '',
			'homepage'      => $latest ? $latest['url'] : '',
			'download_link' => $latest ? $latest['asset'] : '',
			'sections'      => array(
				'changelog' => $latest ? wpautop( esc_html( $latest['notes'] ) ) : '',
			),
		);
	}

	/**
	 * Downloads the release zip: the asset request (with the token) answers a redirect; the
	 * signed address it points to is fetched without the token.
	 */
	public function download( $reply, $package, $upgrader ) {
		$repo = self::settings()['repo'];
		if ( ! is_string( $package ) || ! str_starts_with( $package, self::API . $repo . '/releases/assets/' ) ) {
			return $reply;
		}
		$res = wp_remote_get( $package, array( 'timeout' => 30, 'redirection' => 0, 'headers' => self::headers( 'application/octet-stream' ) ) );
		if ( is_wp_error( $res ) ) {
			return $res;
		}
		$code     = (int) wp_remote_retrieve_response_code( $res );
		$location = (string) wp_remote_retrieve_header( $res, 'location' );
		if ( $code < 300 || $code > 399 || '' === $location ) {
			/* translators: %d: HTTP status */
			return new WP_Error( 'dropoff_files_download_failed', sprintf( __( 'GitHub did not give the release file (answer %d).', 'dropoff-files' ), $code ) );
		}
		if ( ! function_exists( 'download_url' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		return download_url( $location, 300 );
	}

	/* ---------------------------------------------------------------------
	 * Settings: repository, token, "Check now"
	 * ------------------------------------------------------------------ */

	/** The newer version available, or ''. From the last check (no request). */
	public static function newer(): string {
		$latest = get_site_transient( self::CACHE );
		return is_array( $latest ) && $latest['version'] && version_compare( $latest['version'], DROPOFF_FILES_VERSION, '>' ) ? $latest['version'] : '';
	}

	/** The last check, in words (admin bar menu). */
	public static function state_text(): string {
		$s = self::settings();
		if ( '' !== $s['error'] ) {
			/* translators: %s: reason */
			return sprintf( __( 'Update check failed: %s', 'dropoff-files' ), $s['error'] );
		}
		if ( '' !== self::newer() ) {
			/* translators: %s: version */
			return sprintf( __( 'Update to v%s available', 'dropoff-files' ), self::newer() );
		}
		if ( ! $s['checked'] ) {
			return __( 'Not checked yet', 'dropoff-files' );
		}
		/* translators: %s: time */
		return sprintf( __( 'Up to date (checked %s)', 'dropoff-files' ), wp_date( 'j M H:i', $s['checked'] ) );
	}

	/**
	 * "Check for updates now" (admin bar): asks GitHub at once, then back to the same screen.
	 */
	public function check_now(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'dropoff_files_check_updates' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'dropoff-files' ), 403 );
		}
		self::latest( true );
		delete_site_transient( 'update_plugins' ); // The Plugins screen shows "Update now" at once.
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'plugins.php' ) );
		exit;
	}

	/**
	 * "Update now" (admin bar): installs the release in the background, then back to the same
	 * screen. WordPress's own updater screen would leave the page and deactivate the plugin
	 * until its next screen reactivates it; here it stays active, as in an automatic update
	 * (the next page load runs the new code and its migrations).
	 */
	public function update_now(): void {
		if ( ! current_user_can( 'update_plugins' ) || ! check_admin_referer( 'dropoff_files_update_now' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'dropoff-files' ), 403 );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		wp_update_plugins(); // WordPress's list must hold the release for the upgrader to find it.
		$was_active = is_plugin_active( self::BASENAME );
		$skin       = new Automatic_Upgrader_Skin();
		$result     = ( new Plugin_Upgrader( $skin ) )->upgrade( self::BASENAME );
		if ( $was_active && ! is_plugin_active( self::BASENAME ) ) {
			// The upgrader deactivates silently (no hooks ran); undo it the same way, without
			// loading the new files into this request, which still holds the old classes.
			$active   = (array) get_option( 'active_plugins', array() );
			$active[] = self::BASENAME;
			update_option( 'active_plugins', array_values( array_unique( $active ) ) );
		}
		if ( true === $result ) {
			$version = self::newer() ?: DROPOFF_FILES_VERSION;
			/* translators: %s: version */
			$notice = array( 'success', sprintf( __( 'DropOff Files updated to v%s.', 'dropoff-files' ), $version ) );
		} else {
			$error  = is_wp_error( $result ) ? $result : $skin->result;
			$reason = is_wp_error( $error ) ? $error->get_error_message() : ( implode( ' ', array_slice( $skin->get_upgrade_messages(), -1 ) ) ?: __( 'nothing was installed.', 'dropoff-files' ) );
			/* translators: %s: reason */
			$notice = array( 'error', sprintf( __( 'The update failed: %s', 'dropoff-files' ), $reason ) );
		}
		set_transient( 'dropoff_files_update_notice_' . get_current_user_id(), $notice, 5 * MINUTE_IN_SECONDS );
		wp_safe_redirect( wp_get_referer() ?: admin_url( 'plugins.php' ) );
		exit;
	}

	/** The result of "Update now", once, on the screen it returned to. */
	public function update_notice(): void {
		$key    = 'dropoff_files_update_notice_' . get_current_user_id();
		$notice = get_transient( $key );
		if ( ! is_array( $notice ) ) {
			return;
		}
		delete_transient( $key );
		printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $notice[0] ), esc_html( $notice[1] ) );
	}

	public function save(): void {
		if ( ! current_user_can( 'manage_options' ) || ! check_admin_referer( 'dropoff_files_updates' ) ) {
			wp_die( esc_html__( 'Not allowed.', 'dropoff-files' ), 403 );
		}
		$repo = trim( sanitize_text_field( wp_unslash( $_POST['repo'] ?? '' ) ) );
		$repo = preg_match( '#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo ) ? $repo : self::DEFAULT_REPO;
		$changes = array( 'repo' => $repo );
		$token   = trim( (string) wp_unslash( $_POST['token'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- checked by the pattern below.
		$rejected = '' !== $token && ! preg_match( '/^[A-Za-z0-9_]{20,255}$/', $token );
		if ( '' !== $token && ! $rejected ) {
			$changes['token'] = $token;
		}
		if ( ! empty( $_POST['forget'] ) ) {
			$changes['token'] = '';
		}
		self::store( $changes );
		// Check at once, and let WordPress rebuild its list of updates.
		delete_site_transient( self::CACHE );
		self::latest( true );
		if ( $rejected ) {
			self::store( array( 'error' => __( 'The token was not saved: it does not look like a GitHub token (letters, digits and _ only). Copy it again from GitHub.', 'dropoff-files' ) ) );
		}
		delete_site_transient( 'update_plugins' );
		wp_safe_redirect( admin_url( 'edit.php?post_type=' . Dropoff_Files_Post_Type::POST_TYPE . '&page=' . Dropoff_Files_Settings::PAGE ) . '#dropoff-files-updates' );
		exit;
	}

	public static function render_section(): void {
		$s      = self::settings();
		$latest = get_site_transient( self::CACHE );
		?>
		<h2 id="dropoff-files-updates"><?php esc_html_e( 'Updates', 'dropoff-files' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="dropoff_files_updates">
			<?php wp_nonce_field( 'dropoff_files_updates' ); ?>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Installed version', 'dropoff-files' ); ?></th>
					<td>
						<?php echo esc_html( DROPOFF_FILES_VERSION ); ?>
						<?php if ( is_array( $latest ) && $latest['version'] ) : ?>
							— <?php echo esc_html( version_compare( $latest['version'], DROPOFF_FILES_VERSION, '>' ) ? sprintf( /* translators: %s: version */ __( 'version %s available: update it from the Plugins screen.', 'dropoff-files' ), $latest['version'] ) : __( 'up to date.', 'dropoff-files' ) ); ?>
						<?php endif; ?>
						<?php if ( '' !== $s['error'] ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: reason */ __( 'Last check failed: %s', 'dropoff-files' ), $s['error'] ) ); ?></p>
						<?php elseif ( $s['checked'] ) : ?>
							<p class="description"><?php echo esc_html( sprintf( /* translators: %s: date */ __( 'Last checked %s.', 'dropoff-files' ), wp_date( get_option( 'date_format' ) . ' H:i', $s['checked'] ) ) ); ?></p>
						<?php endif; ?>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="dropoff-files-update-repo"><?php esc_html_e( 'GitHub repository', 'dropoff-files' ); ?></label></th>
					<td><input type="text" class="regular-text" id="dropoff-files-update-repo" name="repo" value="<?php echo esc_attr( $s['repo'] ); ?>" spellcheck="false"></td>
				</tr>
				<tr>
					<th scope="row"><label for="dropoff-files-update-token"><?php esc_html_e( 'Access token', 'dropoff-files' ); ?></label></th>
					<td>
						<input type="password" class="regular-text" id="dropoff-files-update-token" name="token" value="" autocomplete="off" spellcheck="false" placeholder="<?php echo esc_attr( '' !== $s['token'] ? __( 'Saved (type a new one to replace it)', 'dropoff-files' ) : 'github_pat_…' ); ?>">
						<?php if ( '' !== $s['token'] ) : ?>
							<label><input type="checkbox" name="forget" value="1"> <?php esc_html_e( 'Forget the saved token', 'dropoff-files' ); ?></label>
						<?php endif; ?>
						<p class="description"><?php esc_html_e( 'Optional for a public repository. For a private one, create a fine-grained token on GitHub (Settings > Developer settings > Fine-grained tokens) for that repository only, with "Contents: Read-only". It is saved here and never shown again.', 'dropoff-files' ); ?></p>
					</td>
				</tr>
			</table>
			<p><button type="submit" class="button"><?php esc_html_e( 'Save and check now', 'dropoff-files' ); ?></button></p>
		</form>
		<?php
	}
}
