<?php
/**
 * Owner side of a drop-off: files grouped by uploader, single downloads, deletes, ZIP building.
 * Every action: manage_options and a nonce.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Admin {

	const SCOPE_PATTERN = '/^(all|u\d+)$/';

	public function register_hooks(): void {
		add_action( 'add_meta_boxes_' . Dropoff_Files_Post_Type::POST_TYPE, array( $this, 'add_meta_box' ) );
		add_action( 'wp_ajax_dropoff_files_zip_step', array( $this, 'ajax_zip_step' ) );
		add_action( 'wp_ajax_dropoff_files_zip_delete', array( $this, 'ajax_zip_delete' ) );
		add_action( 'admin_post_dropoff_files_download', array( $this, 'handle_download' ) );
		add_action( 'admin_post_dropoff_files_preview', array( $this, 'handle_preview' ) );
		add_action( 'admin_post_dropoff_files_delete_file', array( $this, 'handle_delete_file' ) );
		add_action( 'admin_post_dropoff_files_rename_file', array( $this, 'handle_rename_file' ) );
		add_action( 'admin_post_dropoff_files_rename_uploader', array( $this, 'handle_rename_uploader' ) );
		add_action( 'admin_post_dropoff_files_delete_uploader', array( $this, 'handle_delete_uploader' ) );
		add_filter( 'manage_' . Dropoff_Files_Post_Type::POST_TYPE . '_posts_columns', array( $this, 'columns' ), 20 );
		add_action( 'manage_' . Dropoff_Files_Post_Type::POST_TYPE . '_posts_custom_column', array( $this, 'column_content' ), 10, 2 );
	}

	/* ---------------------------------------------------------------------
	 * Data
	 * ------------------------------------------------------------------ */

	/** Uploaders of a drop-off with their ready files' count and size, by name. */
	public static function uploaders( int $dropoff_id ): array {
		global $wpdb;
		$u = Dropoff_Files_Activator::uploaders_table();
		$f = Dropoff_Files_Activator::files_table();
		return $wpdb->get_results( $wpdb->prepare( "SELECT u.*, COUNT(f.id) AS files, COALESCE(SUM(f.size), 0) AS bytes FROM {$u} u LEFT JOIN {$f} f ON f.uploader_id = u.id AND f.status = 'ready' WHERE u.dropoff_id = %d GROUP BY u.id ORDER BY u.name, u.id", $dropoff_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/** Ready files of a drop-off, grouped by uploader id. */
	private static function files_by_uploader( int $dropoff_id ): array {
		global $wpdb;
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Dropoff_Files_Activator::files_table() . " WHERE dropoff_id = %d AND status = 'ready' ORDER BY stored_name", $dropoff_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		$out  = array();
		foreach ( $rows as $row ) {
			$out[ (int) $row->uploader_id ][] = $row;
		}
		return $out;
	}

	private static function action_url( string $action, string $arg, int $id ): string {
		return wp_nonce_url( admin_url( 'admin-post.php?action=dropoff_files_' . $action . '&' . $arg . '=' . $id ), 'dropoff_files_' . $action . '_' . $id );
	}

	/* ---------------------------------------------------------------------
	 * Files box
	 * ------------------------------------------------------------------ */

	public function add_meta_box(): void {
		add_meta_box( 'dropoff-files-files', __( 'Files', 'dropoff-files' ), array( $this, 'render_files_box' ), Dropoff_Files_Post_Type::POST_TYPE, 'normal', 'default' );
	}

	public function render_files_box( WP_Post $post ): void {
		$id        = $post->ID;
		$uploaders = self::uploaders( $id );
		$files     = self::files_by_uploader( $id );
		if ( ! $uploaders ) {
			echo '<p class="description">' . esc_html__( 'No uploads yet.', 'dropoff-files' ) . '</p>';
			return;
		}
		$count = array_sum( array_map( static fn( $u ) => (int) $u->files, $uploaders ) );
		$bytes = array_sum( array_map( static fn( $u ) => (int) $u->bytes, $uploaders ) );
		?>
		<div class="dof-admin">
			<div class="dof-admin-total">
				<p>
					<?php
					echo esc_html( self::totals( count( $uploaders ), (int) $count, $bytes ) );
					?>
				</p>
				<?php $count && self::zip_control( $id, 'all', __( 'ZIP of the whole drop-off', 'dropoff-files' ) ); ?>
			</div>

			<p class="dof-admin-toggles">
				<button type="button" class="button-link dof-toggle-all" data-open="1"><?php esc_html_e( 'Expand all', 'dropoff-files' ); ?></button> ·
				<button type="button" class="button-link dof-toggle-all" data-open="0"><?php esc_html_e( 'Collapse all', 'dropoff-files' ); ?></button>
				<label class="dof-admin-sort"><?php esc_html_e( 'Sort by', 'dropoff-files' ); ?>
					<select>
						<option value="name"><?php esc_html_e( 'Name', 'dropoff-files' ); ?></option>
						<option value="newest"><?php esc_html_e( 'Newest first', 'dropoff-files' ); ?></option>
						<option value="oldest"><?php esc_html_e( 'Oldest first', 'dropoff-files' ); ?></option>
					</select>
				</label>
			</p>

			<?php foreach ( $uploaders as $u ) : ?>
				<?php $mine = $files[ (int) $u->id ] ?? array(); ?>
				<?php // data-latest / data-upload: upload order (row ids grow with each upload); assets/admin/admin.js sorts on them. ?>
				<?php // Collapsed by default when there are several people; assets/admin/admin.js remembers each one's state. ?>
				<details class="dof-admin-uploader" data-key="<?php echo esc_attr( $id . '-' . $u->id ); ?>" data-latest="<?php echo (int) max( array_merge( array( 0 ), array_map( static fn( $f ) => (int) $f->id, $mine ) ) ); ?>" <?php echo 1 === count( $uploaders ) ? 'open' : ''; ?>>
					<summary>
						<strong><?php echo esc_html( '' !== $u->name ? $u->name : __( '(no name)', 'dropoff-files' ) ); ?></strong>
						<span class="description">
							<?php
							/* translators: %d: number of files */
							echo esc_html( sprintf( _n( '%d file', '%d files', (int) $u->files, 'dropoff-files' ), (int) $u->files ) . ' · ' . size_format( (int) $u->bytes, 1 ) );
							?>
						</span>
					</summary>
					<div class="dof-admin-body">
						<?php $link = Dropoff_Files_Uploaders::admin_link( $id, $u ); ?>
						<p class="dof-admin-link">
							<?php if ( '' !== $link ) : ?>
								<button type="button" class="button dof-copy-text" data-copy="<?php echo esc_attr( $link ); ?>"><?php esc_html_e( 'Copy personal link', 'dropoff-files' ); ?></button>
								<span class="description"><?php esc_html_e( 'Opens the page as this person: their files, comments and uploads.', 'dropoff-files' ); ?></span>
								<span class="dof-copy-feedback" aria-live="polite"></span>
							<?php else : ?>
								<span class="description"><?php esc_html_e( 'Personal link: available after this person\'s next visit to the page (uploaded before version 0.9).', 'dropoff-files' ); ?></span>
							<?php endif; ?>
						</p>
						<?php if ( '' !== trim( (string) $u->comment ) ) : ?>
							<p class="dof-admin-comment"><strong><?php esc_html_e( 'General comment:', 'dropoff-files' ); ?></strong> <?php echo nl2br( esc_html( $u->comment ) ); ?></p>
						<?php endif; ?>
						<?php $mine && self::zip_control( $id, 'u' . $u->id, __( 'ZIP of these files', 'dropoff-files' ) ); ?>
						<?php $commented = count( array_filter( $mine, static fn( $f ) => '' !== trim( (string) $f->comment ) ) ); ?>
						<?php if ( $commented ) : ?>
							<p><a href="<?php echo esc_url( self::action_url( 'rename_uploader', 'uploader', (int) $u->id ) ); ?>" data-confirm="<?php echo esc_attr( sprintf( /* translators: 1: number of files, 2: uploader name */ _n( 'Rename %1$d file of %2$s after its comment? They will see the new name.', 'Rename %1$d files of %2$s after their comments? They will see the new names.', $commented, 'dropoff-files' ), $commented, $u->name ) ); ?>"><?php esc_html_e( 'Rename all to comment', 'dropoff-files' ); ?></a></p>
						<?php endif; ?>
						<?php if ( $mine ) : ?>
							<ul class="dof-admin-grid">
							<?php foreach ( $mine as $file ) : ?>
								<li class="dof-admin-card" data-upload="<?php echo (int) $file->id; ?>">
									<?php if ( in_array( $file->mime, Dropoff_Files_Files::PREVIEW_MIMES, true ) ) : ?>
										<?php $preview = self::action_url( 'preview', 'file', (int) $file->id ); ?>
										<button type="button" class="dof-admin-thumb" data-full="<?php echo esc_url( $preview ); ?>" data-name="<?php echo esc_attr( $file->stored_name ); ?>" data-comment="<?php echo esc_attr( $file->comment ); ?>">
											<img src="<?php echo esc_url( add_query_arg( 'thumb', 1, $preview ) ); ?>" alt="<?php echo esc_attr( sprintf( /* translators: %s: file name */ __( 'Enlarge %s', 'dropoff-files' ), $file->stored_name ) ); ?>" loading="lazy" decoding="async">
										</button>
									<?php else : ?>
										<span class="dof-admin-thumb dof-admin-type"><?php echo esc_html( strtoupper( Dropoff_Files_Files::ext( $file->stored_name ) ) ); ?></span>
									<?php endif; ?>
									<a class="dof-admin-name" href="<?php echo esc_url( self::action_url( 'download', 'file', (int) $file->id ) ); ?>" title="<?php esc_attr_e( 'Download', 'dropoff-files' ); ?>"><?php echo esc_html( $file->stored_name ); ?></a>
									<span class="description"><?php echo esc_html( size_format( (int) $file->size, 1 ) . ' · ' . wp_date( 'Y-m-d H:i', (int) strtotime( $file->created_at . ' UTC' ) ) ); ?></span>
									<?php if ( '' !== $file->comment ) : ?>
										<p class="dof-admin-file-comment"><?php echo nl2br( esc_html( $file->comment ) ); ?></p>
										<a href="<?php echo esc_url( self::action_url( 'rename_file', 'file', (int) $file->id ) ); ?>" data-confirm="<?php echo esc_attr( sprintf( /* translators: %s: file name */ __( 'Rename %s after its comment? The uploader will see the new name.', 'dropoff-files' ), $file->stored_name ) ); ?>"><?php esc_html_e( 'Rename to comment', 'dropoff-files' ); ?></a>
									<?php endif; ?>
									<a class="dof-admin-danger" href="<?php echo esc_url( self::action_url( 'delete_file', 'file', (int) $file->id ) ); ?>" data-confirm="<?php echo esc_attr( sprintf( /* translators: %s: file name */ __( 'Delete %s? This cannot be undone.', 'dropoff-files' ), $file->stored_name ) ); ?>"><?php esc_html_e( 'Delete', 'dropoff-files' ); ?></a>
								</li>
							<?php endforeach; ?>
							</ul>
						<?php endif; ?>
						<p><a class="dof-admin-danger" href="<?php echo esc_url( self::action_url( 'delete_uploader', 'uploader', (int) $u->id ) ); ?>" data-confirm="<?php echo esc_attr( sprintf( /* translators: %s: uploader name */ __( 'Delete %s and all their files? This cannot be undone.', 'dropoff-files' ), $u->name ) ); ?>"><?php esc_html_e( 'Delete this person and their files', 'dropoff-files' ); ?></a></p>
					</div>
				</details>
			<?php endforeach; ?>
		</div>
		<?php
	}

	/**
	 * Build / Download / Delete for one archive; assets/admin/admin.js chains the build steps.
	 */
	private static function zip_control( int $dropoff_id, string $scope, string $label ): void {
		$s = Dropoff_Files_Zip::summary( $dropoff_id, $scope );
		?>
		<div class="dof-zip" data-post="<?php echo (int) $dropoff_id; ?>" data-scope="<?php echo esc_attr( $scope ); ?>" data-nonce="<?php echo esc_attr( wp_create_nonce( 'dropoff_files_zip_' . $dropoff_id ) ); ?>">
			<strong><?php echo esc_html( $label ); ?></strong>
			<button type="button" class="button dof-zip-build" <?php echo 'ready' === $s['status'] ? 'hidden' : ''; ?>><?php echo esc_html( 'building' === $s['status'] ? __( 'Continue building ZIP', 'dropoff-files' ) : __( 'Build ZIP', 'dropoff-files' ) ); ?></button>
			<a class="button button-primary dof-zip-download" href="<?php echo esc_url( $s['url'] ); ?>" download <?php echo 'ready' === $s['status'] ? '' : 'hidden'; ?>><?php esc_html_e( 'Download ZIP', 'dropoff-files' ); ?> <span class="dof-zip-size"><?php echo esc_html( $s['size'] ); ?></span></a>
			<button type="button" class="button-link dof-admin-danger dof-zip-delete" <?php echo 'none' === $s['status'] ? 'hidden' : ''; ?>><?php esc_html_e( 'Delete ZIP', 'dropoff-files' ); ?></button>
			<progress max="100" value="<?php echo (int) $s['percent']; ?>" <?php echo 'building' === $s['status'] ? '' : 'hidden'; ?>></progress>
			<span class="dof-zip-status" aria-live="polite"></span>
		</div>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * ZIP (AJAX)
	 * ------------------------------------------------------------------ */

	private static function zip_request(): array {
		$id    = isset( $_POST['post_id'] ) ? absint( $_POST['post_id'] ) : 0;
		$scope = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
		if ( ! current_user_can( 'manage_options' ) || ! check_ajax_referer( 'dropoff_files_zip_' . $id, 'nonce', false ) ) {
			wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'dropoff-files' ) ), 403 );
		}
		if ( Dropoff_Files_Post_Type::POST_TYPE !== get_post_type( $id ) || ! preg_match( self::SCOPE_PATTERN, $scope ) ) {
			wp_send_json_error( array( 'message' => __( 'Unknown archive.', 'dropoff-files' ) ), 404 );
		}
		return array( $id, $scope );
	}

	/** One build step (at most Dropoff_Files_Zip::BUDGET seconds of copying). */
	public function ajax_zip_step(): void {
		[ $id, $scope ] = self::zip_request();
		wp_send_json_success( Dropoff_Files_Zip::step( $id, $scope ) );
	}

	public function ajax_zip_delete(): void {
		[ $id, $scope ] = self::zip_request();
		Dropoff_Files_Zip::invalidate( $id, $scope );
		wp_send_json_success( Dropoff_Files_Zip::summary( $id, $scope ) );
	}

	/* ---------------------------------------------------------------------
	 * Download and deletes
	 * ------------------------------------------------------------------ */

	private static function guard( string $action, int $id ): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dropoff-files' ), 403 );
		}
		check_admin_referer( 'dropoff_files_' . $action . '_' . $id );
	}

	private static function back( int $dropoff_id ): never {
		wp_safe_redirect( admin_url( 'post.php?post=' . $dropoff_id . '&action=edit' ) . '#dropoff-files-files' );
		exit;
	}

	public function handle_download(): void {
		$id = isset( $_GET['file'] ) ? absint( $_GET['file'] ) : 0;
		self::guard( 'download', $id );
		$row  = Dropoff_Files_Files::get( $id );
		$path = $row && 'ready' === $row->status ? Dropoff_Files_Files::abs_path( $row ) : '';
		if ( '' === $path || ! is_file( $path ) ) {
			wp_die( esc_html__( 'This file no longer exists.', 'dropoff-files' ), 404 );
		}
		self::send_file( $path, $row->stored_name );
	}

	/**
	 * A JPEG or PNG shown in the grid: its small copy with &thumb=1 (the original if none can be
	 * made), else the original, for the viewer.
	 */
	public function handle_preview(): void {
		$id = isset( $_GET['file'] ) ? absint( $_GET['file'] ) : 0;
		self::guard( 'preview', $id );
		$row  = Dropoff_Files_Files::get( $id );
		$path = $row && 'ready' === $row->status && in_array( $row->mime, Dropoff_Files_Files::PREVIEW_MIMES, true ) ? Dropoff_Files_Files::abs_path( $row ) : '';
		if ( '' === $path || ! is_file( $path ) ) {
			wp_die( '', '', array( 'response' => 404 ) );
		}
		$thumb = ! empty( $_GET['thumb'] ) ? Dropoff_Files_Files::thumb( $row ) : '';
		if ( '' !== $thumb ) {
			$path      = $thumb;
			$row->mime = 'image/jpeg';
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		header( 'Content-Type: ' . $row->mime );
		header( 'Content-Length: ' . filesize( $path ) );
		header( 'Cache-Control: private, max-age=86400' );
		header( 'X-Content-Type-Options: nosniff' );
		header( "Content-Security-Policy: default-src 'none'; sandbox" );
		readfile( $path );
		exit;
	}

	/**
	 * Streams a file as a download, with Range support so an interrupted download can resume.
	 * Time spent sending does not count toward PHP's time limit on Linux; set_time_limit(0) where allowed.
	 */
	public static function send_file( string $path, string $name ): never {
		$size  = (int) filesize( $path );
		$start = 0;
		$end   = $size - 1;
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? (string) $_SERVER['HTTP_RANGE'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
		if ( preg_match( '/^bytes=(\d*)-(\d*)$/', $range, $m ) && ( '' !== $m[1] || '' !== $m[2] ) ) {
			if ( '' === $m[1] ) {
				$start = max( 0, $size - (int) $m[2] ); // Last N bytes.
			} else {
				$start = (int) $m[1];
				$end   = '' !== $m[2] ? min( (int) $m[2], $size - 1 ) : $size - 1;
			}
			if ( $start > $end || $start >= $size ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
		}
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		$ascii = preg_replace( '/[^\x20-\x7E]|["\\\\]/', '_', $name );
		header( 'Content-Type: application/octet-stream' );
		header( 'Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode( $name ) );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );
		header( 'Cache-Control: private, no-store' );
		$in = fopen( $path, 'rb' );
		fseek( $in, $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $in ) && ! connection_aborted() ) {
			$chunk = fread( $in, (int) min( MB_IN_BYTES, $left ) );
			echo $chunk; // phpcs:ignore WordPress.Security.EscapeOutput
			flush();
			$left -= strlen( $chunk );
		}
		fclose( $in );
		exit;
	}

	public function handle_delete_file(): void {
		$id = isset( $_GET['file'] ) ? absint( $_GET['file'] ) : 0;
		self::guard( 'delete_file', $id );
		$row = Dropoff_Files_Files::get( $id );
		if ( ! $row ) {
			wp_die( esc_html__( 'This file no longer exists.', 'dropoff-files' ), 404 );
		}
		Dropoff_Files_Files::delete( $row );
		Dropoff_Files_Upload::changed( (int) $row->dropoff_id, (int) $row->uploader_id );
		self::back( (int) $row->dropoff_id );
	}

	public function handle_rename_file(): void {
		$id = isset( $_GET['file'] ) ? absint( $_GET['file'] ) : 0;
		self::guard( 'rename_file', $id );
		$row = Dropoff_Files_Files::get( $id );
		if ( ! $row || 'ready' !== $row->status ) {
			wp_die( esc_html__( 'This file no longer exists.', 'dropoff-files' ), 404 );
		}
		$name = Dropoff_Files_Files::rename_to_comment( $row );
		if ( is_wp_error( $name ) ) {
			wp_die( esc_html( $name->get_error_message() ), 400, array( 'back_link' => true ) );
		}
		Dropoff_Files_Upload::changed( (int) $row->dropoff_id, (int) $row->uploader_id ); // ZIPs hold the old name.
		self::back( (int) $row->dropoff_id );
	}

	/**
	 * Renames every file of one person that has a comment, oldest first (it keeps the plain name
	 * when two comments match). A refused comment is skipped and reported; the others go on.
	 */
	public function handle_rename_uploader(): void {
		global $wpdb;
		$id = isset( $_GET['uploader'] ) ? absint( $_GET['uploader'] ) : 0;
		self::guard( 'rename_uploader', $id );
		$uploader = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Dropoff_Files_Activator::uploaders_table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $uploader ) {
			wp_die( esc_html__( 'This uploader no longer exists.', 'dropoff-files' ), 404 );
		}
		$renamed = 0;
		$skipped = array();
		foreach ( array_reverse( Dropoff_Files_Files::for_uploader( $id ) ) as $row ) {
			if ( '' === trim( (string) $row->comment ) ) {
				continue;
			}
			$name = Dropoff_Files_Files::rename_to_comment( $row );
			if ( is_wp_error( $name ) ) {
				$skipped[] = $row->stored_name . ' (' . $name->get_error_message() . ')';
			} elseif ( $name !== $row->stored_name ) {
				++$renamed;
			}
		}
		if ( $renamed ) {
			Dropoff_Files_Upload::changed( (int) $uploader->dropoff_id, $id ); // ZIPs hold the old names.
		}
		/* translators: %d: number of files */
		$message = sprintf( _n( '%d file renamed.', '%d files renamed.', $renamed, 'dropoff-files' ), $renamed );
		if ( $skipped ) {
			/* translators: %s: list of file names with the reason */
			$message .= ' ' . sprintf( __( 'Skipped: %s', 'dropoff-files' ), implode( '; ', $skipped ) );
		}
		Dropoff_Files_Post_Type::queue_notice( $message );
		self::back( (int) $uploader->dropoff_id );
	}

	/**
	 * Deletes an uploader, every file of theirs (finished or not), their folder and their ZIP.
	 * Their browser becomes a new visitor of the page.
	 */
	public function handle_delete_uploader(): void {
		global $wpdb;
		$id = isset( $_GET['uploader'] ) ? absint( $_GET['uploader'] ) : 0;
		self::guard( 'delete_uploader', $id );
		$uploader = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . Dropoff_Files_Activator::uploaders_table() . ' WHERE id = %d', $id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		if ( ! $uploader ) {
			wp_die( esc_html__( 'This uploader no longer exists.', 'dropoff-files' ), 404 );
		}
		self::delete_uploader( $uploader );
		self::back( (int) $uploader->dropoff_id );
	}

	public static function delete_uploader( object $uploader ): void {
		global $wpdb;
		$dropoff_id = (int) $uploader->dropoff_id;
		$rows       = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM ' . Dropoff_Files_Activator::files_table() . ' WHERE uploader_id = %d', $uploader->id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		foreach ( $rows as $row ) {
			Dropoff_Files_Files::delete( $row );
		}
		$dir = Dropoff_Files_Files::uploader_dir( $dropoff_id, (int) $uploader->id );
		if ( is_dir( $dir ) ) {
			Dropoff_Files_Storage::delete_tree( $dir );
		}
		$wpdb->delete( Dropoff_Files_Activator::uploaders_table(), array( 'id' => (int) $uploader->id ) );
		Dropoff_Files_Upload::changed( $dropoff_id, (int) $uploader->id );
	}

	/* ---------------------------------------------------------------------
	 * List column
	 * ------------------------------------------------------------------ */

	public function columns( array $columns ): array {
		$date = $columns['date'] ?? null;
		unset( $columns['date'] );
		$columns['dropoff_files_files'] = __( 'Files', 'dropoff-files' );
		if ( null !== $date ) {
			$columns['date'] = $date;
		}
		return $columns;
	}

	public function column_content( string $column, int $post_id ): void {
		if ( 'dropoff_files_files' !== $column ) {
			return;
		}
		$uploaders = self::uploaders( $post_id );
		$files     = array_sum( array_map( static fn( $u ) => (int) $u->files, $uploaders ) );
		$bytes     = array_sum( array_map( static fn( $u ) => (int) $u->bytes, $uploaders ) );
		echo esc_html( $uploaders ? self::totals( count( $uploaders ), $files, $bytes ) : '—' );
	}

	/** "2 uploaders · 5 files · 52.1 MB". */
	private static function totals( int $uploaders, int $files, int $bytes ): string {
		/* translators: %d: number of uploaders */
		return sprintf( _n( '%d uploader', '%d uploaders', $uploaders, 'dropoff-files' ), $uploaders )
			/* translators: %d: number of files */
			. ' · ' . sprintf( _n( '%d file', '%d files', $files, 'dropoff-files' ), $files )
			. ' · ' . size_format( $bytes, 1 );
	}
}
