<?php
/**
 * What falls behind a drop-off's page: confetti, a round image (rolling as it drops), both,
 * or nothing. Chosen per drop-off.
 *
 * The round image is cut in the admin's browser (assets/admin/reframe.js): a 256 x 256 PNG,
 * transparent outside the circle, since no image library is guaranteed on the server. The
 * original and the framing are kept so it can be reframed later. Files live in the drop-off's
 * private folder ({token}/_decoration/), so they follow a regenerated link and go with the drop-off.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Decoration {

	const MODES        = array( 'confetti', 'image', 'both', 'none' );
	const MODE_META    = 'decoration';      // Post meta through Dropoff_Files_Post_Type::get/set.
	const IMAGE_META   = '_dropoff_files_flake';
	const DIR          = '_decoration';
	const SIZE         = 256;
	const ORIGINAL_MAX = 20 * MB_IN_BYTES;
	const ORIGINAL_MIMES = array(
		'image/jpeg' => 'jpg',
		'image/png'  => 'png',
		'image/webp' => 'webp',
	);

	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . Dropoff_Files_Post_Type::POST_TYPE, array( $this, 'add_meta_box' ) );
		add_action( 'save_post_' . Dropoff_Files_Post_Type::POST_TYPE, array( $this, 'save_mode' ), 20 );
		add_action( 'wp_ajax_dropoff_files_flake_upload', array( $this, 'ajax_upload' ) );
		add_action( 'wp_ajax_dropoff_files_flake_delete', array( $this, 'ajax_delete' ) );
		add_action( 'wp_ajax_dropoff_files_flake_file', array( $this, 'ajax_file' ) );
	}

	/** 'confetti' (the default), 'image', 'both' or 'none'. */
	public static function mode( int $dropoff_id ): string {
		$mode = Dropoff_Files_Post_Type::get( $dropoff_id, self::MODE_META );
		return in_array( $mode, self::MODES, true ) ? $mode : 'confetti';
	}

	/** @return array{crop: array, ext: string, ver: int}|null */
	public static function image( int $dropoff_id ): ?array {
		$meta = get_post_meta( $dropoff_id, self::IMAGE_META, true );
		return is_array( $meta ) && is_file( self::path( $dropoff_id, 'flake.png' ) ) ? $meta : null;
	}

	private static function dir( int $dropoff_id ): string {
		return Dropoff_Files_Storage::dropoff_dir( Dropoff_Files_Post_Type::get( $dropoff_id, 'token' ) ) . '/' . self::DIR;
	}

	private static function path( int $dropoff_id, string $name ): string {
		return self::dir( $dropoff_id ) . '/' . $name;
	}

	/**
	 * What the page script needs: the mode and, when it uses the image, the image's address.
	 * Image or Both without an image falls back to confetti.
	 */
	public static function page_data( int $dropoff_id, string $page_url ): array {
		$mode  = self::mode( $dropoff_id );
		$image = in_array( $mode, array( 'image', 'both' ), true ) ? self::image( $dropoff_id ) : null;
		if ( ! $image && in_array( $mode, array( 'image', 'both' ), true ) ) {
			$mode = 'confetti';
		}
		return array(
			'mode'  => $mode,
			'image' => $image ? add_query_arg( 'flake', (int) $image['ver'], $page_url ) : '',
		);
	}

	/**
	 * The round image for the page (the router calls this after the password check). 404 when
	 * the drop-off does not use it.
	 */
	public static function serve( int $dropoff_id ): never {
		$path = self::path( $dropoff_id, 'flake.png' );
		if ( ! in_array( self::mode( $dropoff_id ), array( 'image', 'both' ), true ) || ! is_file( $path ) ) {
			Dropoff_Files_Router::render_not_found();
		}
		self::send( $path, 'image/png', 'private, max-age=31536000' ); // The address changes with every new image.
	}

	private static function send( string $path, string $mime, string $cache ): never {
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		header_remove( 'Content-Security-Policy' );
		header_remove( 'Pragma' );
		header_remove( 'Expires' );
		header( 'Content-Type: ' . $mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Cache-Control: ' . $cache );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		readfile( $path );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * Edit screen
	 * ------------------------------------------------------------------ */

	public function add_meta_box(): void {
		add_meta_box( 'dropoff-files-decoration', __( 'Falling decoration', 'dropoff-files' ), array( $this, 'render_box' ), Dropoff_Files_Post_Type::POST_TYPE, 'side', 'default' );
	}

	public function render_box( WP_Post $post ): void {
		$id    = $post->ID;
		$mode  = self::mode( $id );
		$image = self::image( $id );
		$file  = static fn( string $kind ): string => add_query_arg(
			array(
				'action'  => 'dropoff_files_flake_file',
				'post_id' => $id,
				'kind'    => $kind,
				'v'       => $image ? (int) $image['ver'] : 0,
				'nonce'   => wp_create_nonce( 'dropoff_files_flake_' . $id ),
			),
			admin_url( 'admin-ajax.php' )
		);
		$labels = array(
			'confetti' => __( 'Confetti', 'dropoff-files' ),
			'image'    => __( 'Round image', 'dropoff-files' ),
			'both'     => __( 'Both', 'dropoff-files' ),
			'none'     => __( 'Nothing', 'dropoff-files' ),
		);
		?>
		<div class="dof-deco" data-post="<?php echo (int) $id; ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'dropoff_files_flake_' . $id ) ); ?>" data-original="<?php echo esc_url( $image ? $file( 'original' ) : '' ); ?>" data-crop="<?php echo esc_attr( (string) wp_json_encode( $image['crop'] ?? null ) ); ?>">
			<p>
				<?php foreach ( $labels as $value => $label ) : ?>
					<label><input type="radio" name="dropoff_files[decoration]" value="<?php echo esc_attr( $value ); ?>" <?php checked( $mode, $value ); ?>> <?php echo esc_html( $label ); ?></label><br>
				<?php endforeach; ?>
			</p>
			<p class="dof-deco-row">
				<img class="dof-deco-preview" alt="<?php esc_attr_e( 'Round image', 'dropoff-files' ); ?>" src="<?php echo esc_url( $image ? $file( 'flake' ) : '' ); ?>" <?php echo $image ? '' : 'hidden'; ?>>
				<span>
					<button type="button" class="button dof-deco-choose"><?php esc_html_e( 'Choose image…', 'dropoff-files' ); ?></button>
					<button type="button" class="button-link dof-deco-reframe" <?php echo $image ? '' : 'hidden'; ?>><?php esc_html_e( 'Reframe', 'dropoff-files' ); ?></button>
					<button type="button" class="button-link dof-admin-danger dof-deco-remove" <?php echo $image ? '' : 'hidden'; ?>><?php esc_html_e( 'Remove', 'dropoff-files' ); ?></button>
				</span>
				<input type="file" class="dof-deco-file" accept="image/jpeg,image/png,image/webp" hidden>
			</p>
			<p class="description"><?php esc_html_e( 'JPEG, PNG or WebP, cut into a circle. It falls like snowflakes, rolling as it drops. "Round image" or "Both" without an image shows confetti.', 'dropoff-files' ); ?></p>
			<span class="dof-deco-status" aria-live="polite"></span>
		</div>
		<?php
	}

	/** The mode is saved with the drop-off (its Update button). */
	public function save_mode( int $post_id ): void {
		if ( ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) || ! current_user_can( 'manage_options' )
			|| ! isset( $_POST[ Dropoff_Files_Post_Type::NONCE ] ) || ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST[ Dropoff_Files_Post_Type::NONCE ] ) ), 'dropoff_files_save_' . $post_id ) ) {
			return;
		}
		$mode = sanitize_key( wp_unslash( $_POST['dropoff_files']['decoration'] ?? '' ) ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( in_array( $mode, self::MODES, true ) ) {
			Dropoff_Files_Post_Type::set( $post_id, self::MODE_META, $mode );
		}
	}

	/* ---------------------------------------------------------------------
	 * AJAX (admin)
	 * ------------------------------------------------------------------ */

	private static function request(): int {
		$id = isset( $_REQUEST['post_id'] ) ? absint( $_REQUEST['post_id'] ) : 0; // phpcs:ignore WordPress.Security.NonceVerification
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'dropoff_files_flake_' . $id, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'dropoff-files' ) ), 403 );
		}
		if ( Dropoff_Files_Post_Type::POST_TYPE !== get_post_type( $id ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown drop-off.', 'dropoff-files' ) ), 404 );
		}
		return $id;
	}

	private static function fail( string $message, int $status = 400 ): never {
		wp_send_json_error( array( 'message' => $message ), $status );
	}

	/** An uploaded file of the request, or null. */
	private static function uploaded( string $key ): ?array {
		$f = $_FILES[ $key ] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		return is_array( $f ) && UPLOAD_ERR_OK === ( $f['error'] ?? UPLOAD_ERR_NO_FILE ) && is_uploaded_file( $f['tmp_name'] ) ? $f : null;
	}

	/**
	 * Saves a framing: the round image (always) and, for a new picture, its original.
	 */
	public function ajax_upload(): void {
		$id    = self::request();
		$flake = self::uploaded( 'flake' );
		$orig  = self::uploaded( 'original' );
		$crop  = json_decode( (string) wp_unslash( $_POST['crop'] ?? '' ), true ); // phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput
		$finfo = new finfo( FILEINFO_MIME_TYPE );

		$size = $flake ? getimagesize( $flake['tmp_name'] ) : false;
		if ( ! $flake || 'image/png' !== $finfo->file( $flake['tmp_name'] ) || ! $size || self::SIZE !== $size[0] || self::SIZE !== $size[1] ) {
			self::fail( __( 'The round image must be a 256 x 256 PNG.', 'dropoff-files' ), 415 );
		}
		if ( ! is_array( $crop ) || ! is_numeric( $crop['cx'] ?? null ) || ! is_numeric( $crop['cy'] ?? null ) || ! is_numeric( $crop['zoom'] ?? null ) ) {
			self::fail( __( 'The framing is missing.', 'dropoff-files' ) );
		}
		$old = get_post_meta( $id, self::IMAGE_META, true );
		$ext = is_array( $old ) ? (string) $old['ext'] : '';
		if ( $orig ) {
			$mime = (string) $finfo->file( $orig['tmp_name'] );
			if ( (int) $orig['size'] > self::ORIGINAL_MAX || ! isset( self::ORIGINAL_MIMES[ $mime ] ) || ! getimagesize( $orig['tmp_name'] ) ) {
				self::fail( __( 'Choose a JPEG, PNG or WebP image of 20 MB at most.', 'dropoff-files' ), 415 );
			}
			$ext = self::ORIGINAL_MIMES[ $mime ];
		} elseif ( '' === $ext || ! is_file( self::path( $id, 'original.' . $ext ) ) ) {
			self::fail( __( 'Choose an image first.', 'dropoff-files' ) );
		}

		if ( '' === Dropoff_Files_Post_Type::get( $id, 'token' ) ) {
			Dropoff_Files_Post_Type::assign_token( $id ); // A drop-off never saved yet.
		}
		$dir = self::dir( $id );
		if ( ! wp_mkdir_p( $dir ) ) {
			self::fail( __( 'The image could not be stored.', 'dropoff-files' ), 500 );
		}
		if ( $orig ) {
			foreach ( glob( $dir . '/original.*' ) ?: array() as $previous ) {
				unlink( $previous );
			}
			move_uploaded_file( $orig['tmp_name'], $dir . '/original.' . $ext );
		}
		move_uploaded_file( $flake['tmp_name'], $dir . '/flake.png' );

		$meta = array(
			'crop' => array(
				'cx'   => min( 1, max( 0, (float) $crop['cx'] ) ),
				'cy'   => min( 1, max( 0, (float) $crop['cy'] ) ),
				'zoom' => min( 20, max( 1, (float) $crop['zoom'] ) ),
			),
			'ext'  => $ext,
			'ver'  => time(),
		);
		update_post_meta( $id, self::IMAGE_META, $meta );
		wp_send_json_success( array( 'ver' => $meta['ver'] ) );
	}

	public function ajax_delete(): void {
		$id  = self::request();
		$dir = self::dir( $id );
		if ( is_dir( $dir ) ) {
			Dropoff_Files_Storage::delete_tree( $dir );
		}
		delete_post_meta( $id, self::IMAGE_META );
		wp_send_json_success();
	}

	/** The round image or the original, for the box and the reframing window. */
	public function ajax_file(): void {
		$id    = self::request();
		$image = self::image( $id );
		$kind  = sanitize_key( wp_unslash( $_GET['kind'] ?? '' ) ); // phpcs:ignore WordPress.Security.NonceVerification
		$path  = '';
		if ( $image && 'flake' === $kind ) {
			$path = self::path( $id, 'flake.png' );
		} elseif ( $image && 'original' === $kind ) {
			$path = self::path( $id, 'original.' . $image['ext'] );
		}
		if ( '' === $path || ! is_file( $path ) ) {
			wp_die( '', '', array( 'response' => 404 ) );
		}
		self::send( $path, (string) ( new finfo( FILEINFO_MIME_TYPE ) )->file( $path ), 'private, max-age=31536000' );
	}
}
