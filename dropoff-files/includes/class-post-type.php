<?php
/**
 * "Drop-off" post type: admin-only, invisible on the public site, fields stored as post meta.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Post_Type {

	const POST_TYPE   = 'dropoff_files';
	const META_PREFIX = '_dropoff_files_';
	const URL_BASE    = 'dropoff'; // Public page served from phase 2: /dropoff/{token}/.
	const NONCE       = 'dropoff_files_meta_nonce';
	const STATUSES    = array( 'open', 'closed' );
	const INTRO_MAX   = 5000;

	public function register_hooks(): void {
		add_action( 'init', array( $this, 'register' ) );
		add_action( 'add_meta_boxes_' . self::POST_TYPE, array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post_' . self::POST_TYPE, array( $this, 'save' ), 10, 2 );
		add_action( 'before_delete_post', array( $this, 'delete_dropoff_data' ), 10, 2 );
		add_action( 'wp_ajax_dropoff_files_regenerate_token', array( $this, 'ajax_regenerate_token' ) );
		add_action( 'admin_notices', array( $this, 'show_notice' ) );
		add_filter( 'manage_' . self::POST_TYPE . '_posts_columns', array( $this, 'columns' ) );
		add_action( 'manage_' . self::POST_TYPE . '_posts_custom_column', array( $this, 'column_content' ), 10, 2 );
		add_filter( 'post_updated_messages', array( $this, 'updated_messages' ) );
	}

	public function register(): void {
		// Every capability maps to manage_options: only administrators see drop-offs.
		$caps = array_fill_keys(
			array(
				'edit_post', 'read_post', 'delete_post', 'edit_posts', 'edit_others_posts', 'publish_posts',
				'read_private_posts', 'delete_posts', 'delete_private_posts', 'delete_published_posts',
				'delete_others_posts', 'edit_private_posts', 'edit_published_posts', 'create_posts',
			),
			'manage_options'
		);

		register_post_type(
			self::POST_TYPE,
			array(
				'labels'              => array(
					'name'               => __( 'Drop-offs', 'dropoff-files' ),
					'singular_name'      => __( 'Drop-off', 'dropoff-files' ),
					'menu_name'          => __( 'Drop-offs', 'dropoff-files' ),
					'all_items'          => __( 'All drop-offs', 'dropoff-files' ),
					'add_new'            => __( 'Add drop-off', 'dropoff-files' ),
					'add_new_item'       => __( 'Add drop-off', 'dropoff-files' ),
					'edit_item'          => __( 'Edit drop-off', 'dropoff-files' ),
					'new_item'           => __( 'New drop-off', 'dropoff-files' ),
					'search_items'       => __( 'Search drop-offs', 'dropoff-files' ),
					'not_found'          => __( 'No drop-offs found.', 'dropoff-files' ),
					'not_found_in_trash' => __( 'No drop-offs found in Trash.', 'dropoff-files' ),
				),
				'public'              => false,
				'publicly_queryable'  => false,
				'exclude_from_search' => true,
				'show_ui'             => true,
				'show_in_menu'        => true,
				'show_in_nav_menus'   => false,
				'show_in_admin_bar'   => false,
				'show_in_rest'        => false,
				'has_archive'         => false,
				'rewrite'             => false,
				'query_var'           => false,
				'menu_icon'           => 'dashicons-upload',
				'menu_position'       => 1, // First in the sidebar, above Dashboard (2).
				'supports'            => array( 'title' ),
				'capabilities'        => $caps,
				'map_meta_cap'        => false,
			)
		);
	}

	/* ---------------------------------------------------------------------
	 * Meta helpers
	 * ------------------------------------------------------------------ */

	/**
	 * The title as typed, as plain text ("&" stays "&", not "&#038;"). Escape on output.
	 */
	public static function title( int $post_id ): string {
		return trim( html_entity_decode( (string) get_post_field( 'post_title', $post_id, 'raw' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
	}

	public static function get( int $post_id, string $key ): string {
		return (string) get_post_meta( $post_id, self::META_PREFIX . $key, true );
	}

	public static function set( int $post_id, string $key, string $value ): void {
		if ( '' === $value ) {
			delete_post_meta( $post_id, self::META_PREFIX . $key );
		} else {
			update_post_meta( $post_id, self::META_PREFIX . $key, $value );
		}
	}

	/** 'open' or 'closed'. A drop-off with no status saved yet is open. */
	public static function status( int $post_id ): string {
		return self::get( $post_id, 'status' ) ?: 'open';
	}

	/**
	 * Whether the public page answers: published and Open. Drafts, pending and trash count as closed.
	 */
	public static function is_open( int $post_id ): bool {
		return 'publish' === get_post_status( $post_id ) && 'open' === self::status( $post_id );
	}

	public static function page_url( int $post_id ): string {
		return home_url( '/' . self::URL_BASE . '/' . self::get( $post_id, 'token' ) . '/' );
	}

	/**
	 * Drop-off ID for a token, or 0. Used by the public page (phase 2) and for uniqueness.
	 */
	public static function find_by_token( string $token ): int {
		if ( ! Dropoff_Files_Storage::is_valid_token( $token ) ) {
			return 0;
		}
		$ids = get_posts(
			array(
				'post_type'      => self::POST_TYPE,
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => self::META_PREFIX . 'token', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => $token, // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/**
	 * Gives a drop-off its first token and folder. Returns the token, or '' if the folder cannot be created.
	 */
	public static function assign_token( int $post_id ): string {
		$token = self::new_unique_token();
		if ( ! Dropoff_Files_Storage::create_dropoff_dir( $token ) ) {
			return '';
		}
		self::set( $post_id, 'token', $token );
		return $token;
	}

	private static function new_unique_token(): string {
		do {
			$token = Dropoff_Files_Storage::generate_token();
		} while ( self::find_by_token( $token ) || file_exists( Dropoff_Files_Storage::dropoff_dir( $token ) ) );
		return $token;
	}

	/* ---------------------------------------------------------------------
	 * Password: the page checks the hash; a sealed copy lets the editor show it again,
	 * since the owner shares it with the invited people. Never stored in clear.
	 * ------------------------------------------------------------------ */

	public static function has_password( int $post_id ): bool {
		return '' !== self::get( $post_id, 'password_hash' );
	}

	public static function check_password( int $post_id, string $password ): bool {
		$hash = self::get( $post_id, 'password_hash' );
		return '' !== $hash && wp_check_password( $password, $hash );
	}

	/**
	 * Encrypts a secret the admin must be able to read again (drop-off password, personal keys),
	 * with a key derived from the site's salts: never in clear in the database.
	 */
	public static function seal( string $plain ): string {
		$iv  = random_bytes( 12 );
		$tag = '';
		$out = openssl_encrypt( $plain, 'aes-256-gcm', self::seal_key(), OPENSSL_RAW_DATA, $iv, $tag );
		return false === $out ? '' : base64_encode( $iv . $tag . $out ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
	}

	/** The password as typed, or '' when there is none or it cannot be read (salts changed). */
	public static function saved_password( int $post_id ): string {
		return self::unseal( self::get( $post_id, 'password_sealed' ) );
	}

	/** The secret sealed by seal(), or '' when it cannot be read (salts changed). */
	public static function unseal( string $sealed ): string {
		$raw = base64_decode( $sealed, true ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions
		if ( false === $raw || strlen( $raw ) < 29 ) {
			return '';
		}
		$plain = openssl_decrypt( substr( $raw, 28 ), 'aes-256-gcm', self::seal_key(), OPENSSL_RAW_DATA, substr( $raw, 0, 12 ), substr( $raw, 12, 16 ) );
		return false === $plain ? '' : $plain;
	}

	private static function seal_key(): string {
		return hash( 'sha256', 'dropoff-files-password|' . wp_salt( 'secure_auth' ), true );
	}

	/* ---------------------------------------------------------------------
	 * Edit screen
	 * ------------------------------------------------------------------ */

	public function add_meta_boxes(): void {
		add_meta_box( 'dropoff-files-intro', __( 'Intro text', 'dropoff-files' ), array( $this, 'render_intro_box' ), self::POST_TYPE, 'normal', 'high' );
		add_meta_box( 'dropoff-files-access', __( 'Access', 'dropoff-files' ), array( $this, 'render_access_box' ), self::POST_TYPE, 'side', 'high' );
	}

	public function render_intro_box( WP_Post $post ): void {
		wp_nonce_field( 'dropoff_files_save_' . $post->ID, self::NONCE );
		?>
		<textarea name="dropoff_files[intro]" rows="6" class="widefat" maxlength="<?php echo (int) self::INTRO_MAX; ?>"><?php echo esc_textarea( self::get( $post->ID, 'intro' ) ); ?></textarea>
		<p class="description"><?php esc_html_e( 'Optional instructions shown under the title on the drop-off page. Plain text; line breaks are kept.', 'dropoff-files' ); ?></p>
		<?php
	}

	public function render_access_box( WP_Post $post ): void {
		$id     = $post->ID;
		$token  = self::get( $id, 'token' );
		$status = self::status( $id );
		?>
		<div class="dropoff-files-access">
			<p><strong><?php esc_html_e( 'Secret link', 'dropoff-files' ); ?></strong></p>
			<?php if ( '' === $token ) : ?>
				<p class="description"><?php esc_html_e( 'The secret link is created when the drop-off is saved.', 'dropoff-files' ); ?></p>
			<?php else : ?>
				<textarea readonly rows="3" class="widefat dropoff-files-link" spellcheck="false"><?php echo esc_textarea( self::page_url( $id ) ); ?></textarea>
				<p>
					<button type="button" class="button dropoff-files-copy"><?php esc_html_e( 'Copy', 'dropoff-files' ); ?></button>
					<button type="button" class="button dropoff-files-regenerate" data-post="<?php echo (int) $id; ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'dropoff_files_regenerate_' . $id ) ); ?>"><?php esc_html_e( 'Regenerate', 'dropoff-files' ); ?></button>
					<span class="dropoff-files-feedback" aria-live="polite"></span>
				</p>
				<p><a class="button dropoff-files-view" href="<?php echo esc_url( self::page_url( $id ) ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View gallery', 'dropoff-files' ); ?></a></p>
			<?php endif; ?>

			<p><strong><?php esc_html_e( 'Status', 'dropoff-files' ); ?></strong></p>
			<p>
				<label><input type="radio" name="dropoff_files[status]" value="open" <?php checked( 'open', $status ); ?>> <?php esc_html_e( 'Open', 'dropoff-files' ); ?></label><br>
				<label><input type="radio" name="dropoff_files[status]" value="closed" <?php checked( 'closed', $status ); ?>> <?php esc_html_e( 'Closed', 'dropoff-files' ); ?></label>
			</p>
			<p class="description"><?php esc_html_e( 'Closed: the page answers "not found"; files and your downloads are kept. A drop-off that is not published is closed too.', 'dropoff-files' ); ?></p>

			<p><label for="dropoff-files-password"><strong><?php esc_html_e( 'Password', 'dropoff-files' ); ?></strong></label></p>
			<input type="text" id="dropoff-files-password" name="dropoff_files[password]" class="widefat" autocomplete="off" spellcheck="false" value="<?php echo esc_attr( self::saved_password( $id ) ); ?>">
			<p class="description"><?php esc_html_e( 'Optional. Empty: no password.', 'dropoff-files' ); ?></p>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Save
	 * ------------------------------------------------------------------ */

	public function save( int $post_id, WP_Post $post ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || wp_is_post_revision( $post_id ) || 'auto-draft' === $post->post_status ) {
			return;
		}
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// Every saved drop-off owns a token and a folder, even when created without the form.
		if ( '' === self::get( $post_id, 'token' ) && '' === self::assign_token( $post_id ) ) {
			self::queue_notice( __( 'The drop-off folder could not be created. Check the permissions of wp-content/uploads.', 'dropoff-files' ) );
		}

		if ( ! isset( $_POST[ self::NONCE ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ self::NONCE ] ) ), 'dropoff_files_save_' . $post_id ) ) {
			return;
		}
		$in = isset( $_POST['dropoff_files'] ) && is_array( $_POST['dropoff_files'] ) ? wp_unslash( $_POST['dropoff_files'] ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput

		self::set( $post_id, 'intro', mb_substr( sanitize_textarea_field( (string) ( $in['intro'] ?? '' ) ), 0, self::INTRO_MAX ) );
		$status = (string) ( $in['status'] ?? '' );
		self::set( $post_id, 'status', in_array( $status, self::STATUSES, true ) ? $status : 'open' );

		// Leading/trailing spaces are dropped: easy to paste by mistake, hard for invitees to type.
		$password = trim( (string) ( $in['password'] ?? '' ) );
		if ( '' === $password ) {
			self::set( $post_id, 'password_hash', '' );
			self::set( $post_id, 'password_sealed', '' );
		} elseif ( $password !== self::saved_password( $post_id ) ) {
			self::set( $post_id, 'password_hash', wp_hash_password( $password ) );
			self::set( $post_id, 'password_sealed', self::seal( $password ) );
		}
	}

	/* ---------------------------------------------------------------------
	 * Secret link regeneration: the old URL dies, files and uploaders are kept.
	 * ------------------------------------------------------------------ */

	public function ajax_regenerate_token(): void {
		$post_id = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;

		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'dropoff_files_regenerate_' . $post_id, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'dropoff-files' ) ), 403 );
		}
		if ( self::POST_TYPE !== get_post_type( $post_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown drop-off.', 'dropoff-files' ) ), 404 );
		}

		$new = self::regenerate_token( $post_id );
		if ( '' === $new ) {
			wp_send_json_error( array( 'message' => __( 'The drop-off folder could not be renamed. The current link is unchanged.', 'dropoff-files' ) ), 500 );
		}
		wp_send_json_success( array( 'url' => self::page_url( $post_id ) ) );
	}

	/**
	 * Returns the new token, or '' when the folder could not be renamed (nothing changed).
	 */
	public static function regenerate_token( int $post_id ): string {
		$old = self::get( $post_id, 'token' );
		$new = self::new_unique_token();
		if ( ! Dropoff_Files_Storage::rename_dropoff_dir( $old, $new ) ) {
			return '';
		}
		self::set( $post_id, 'token', $new );

		/**
		 * Fires after a drop-off's secret link changed (ZIPs hook in from phase 4).
		 */
		do_action( 'dropoff_files_token_regenerated', $post_id, $old, $new );
		return $new;
	}

	/* ---------------------------------------------------------------------
	 * Permanent deletion: folder and table rows go with the post. Trashing keeps everything.
	 * ------------------------------------------------------------------ */

	public function delete_dropoff_data( int $post_id, WP_Post $post ): void {
		if ( self::POST_TYPE !== $post->post_type ) {
			return;
		}
		global $wpdb;

		$token = self::get( $post_id, 'token' );
		if ( '' !== $token ) {
			Dropoff_Files_Storage::delete_dropoff_dir( $token );
		}
		// Partial files of uploads in progress live in the shared temp folder, not in the drop-off's.
		$uploading = $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM ' . Dropoff_Files_Activator::files_table() . " WHERE dropoff_id = %d AND status = 'uploading'", $post_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $uploading as $file_id ) {
			$part = Dropoff_Files_Files::part_path( (int) $file_id );
			if ( is_file( $part ) ) {
				unlink( $part );
			}
		}
		$wpdb->delete( Dropoff_Files_Activator::files_table(), array( 'dropoff_id' => $post_id ), array( '%d' ) );
		$wpdb->delete( Dropoff_Files_Activator::uploaders_table(), array( 'dropoff_id' => $post_id ), array( '%d' ) );

		/**
		 * Fires after a drop-off's files and rows are deleted (ZIPs hook in from phase 4).
		 */
		do_action( 'dropoff_files_dropoff_deleted', $post_id, $token );
	}

	/* ---------------------------------------------------------------------
	 * List table and notices
	 * ------------------------------------------------------------------ */

	public function columns( array $columns ): array {
		$date = $columns['date'] ?? null;
		unset( $columns['date'] );
		$columns['dropoff_files_status'] = __( 'Status', 'dropoff-files' );
		if ( null !== $date ) {
			$columns['date'] = $date;
		}
		return $columns;
	}

	public function column_content( string $column, int $post_id ): void {
		if ( 'dropoff_files_status' !== $column ) {
			return;
		}
		echo esc_html( self::is_open( $post_id ) ? __( 'Open', 'dropoff-files' ) : __( 'Closed', 'dropoff-files' ) );
		if ( self::has_password( $post_id ) ) {
			echo ' · ' . esc_html__( 'Password', 'dropoff-files' );
		}
	}

	/**
	 * "Drop-off updated." instead of "Post updated.", without the "View post" link.
	 */
	public function updated_messages( array $messages ): array {
		$updated = __( 'Drop-off updated.', 'dropoff-files' );
		$messages[ self::POST_TYPE ] = array(
			0  => '',
			1  => $updated,
			2  => $updated,
			3  => $updated,
			4  => $updated,
			5  => $updated,
			6  => __( 'Drop-off published.', 'dropoff-files' ),
			7  => __( 'Drop-off saved.', 'dropoff-files' ),
			8  => __( 'Drop-off submitted.', 'dropoff-files' ),
			9  => __( 'Drop-off scheduled.', 'dropoff-files' ),
			10 => __( 'Drop-off draft updated.', 'dropoff-files' ),
		);
		return $messages;
	}

	public static function queue_notice( string $message ): void {
		$key        = 'dropoff_files_notice_' . get_current_user_id();
		$messages   = (array) get_transient( $key );
		$messages[] = $message;
		set_transient( $key, array_filter( $messages ), MINUTE_IN_SECONDS );
	}

	public function show_notice(): void {
		$key      = 'dropoff_files_notice_' . get_current_user_id();
		$messages = get_transient( $key );
		if ( ! $messages ) {
			return;
		}
		delete_transient( $key );
		foreach ( (array) $messages as $message ) {
			printf( '<div class="notice notice-warning is-dismissible"><p>%s</p></div>', esc_html( $message ) );
		}
	}
}
