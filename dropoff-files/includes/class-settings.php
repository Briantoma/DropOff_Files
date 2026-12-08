<?php
/**
 * Global settings: Drop-offs → Settings.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Settings {

	const OPTION = 'dropoff_files_settings';
	const PAGE   = 'dropoff-files-settings';

	const DEFAULTS = array(
		'max_files'           => 200, // Per uploader (browser) per drop-off.
		'max_gb'              => 10,  // Per uploader per drop-off.
		'disk_cap_gb'         => 30,  // Whole plugin.
		'notify_email'        => '',  // Empty: the WordPress admin email.
		'delete_on_uninstall' => false,
	);

	public static function add_defaults(): void {
		add_option( self::OPTION, self::DEFAULTS );
	}

	public static function get(): array {
		$saved = get_option( self::OPTION, array() );
		return array_merge( self::DEFAULTS, is_array( $saved ) ? $saved : array() );
	}

	public static function notify_email(): string {
		$email = self::get()['notify_email'];
		return '' !== $email ? $email : (string) get_option( 'admin_email' );
	}

	public function register_hooks(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_init', array( $this, 'register_setting' ) );
		add_action( 'admin_post_dropoff_files_refresh_usage', array( $this, 'handle_refresh_usage' ) );
		add_action( 'admin_post_dropoff_files_clear_zips', array( $this, 'handle_clear_zips' ) );
	}

	public function add_page(): void {
		add_submenu_page(
			'edit.php?post_type=' . Dropoff_Files_Post_Type::POST_TYPE,
			__( 'DropOff Files settings', 'dropoff-files' ),
			__( 'Settings', 'dropoff-files' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render_page' )
		);
	}

	public function register_setting(): void {
		register_setting(
			self::OPTION,
			self::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => self::DEFAULTS,
			)
		);
	}

	public function sanitize( $input ): array {
		$input = is_array( $input ) ? $input : array();
		$old   = self::get();

		$email = trim( (string) ( $input['notify_email'] ?? '' ) );
		if ( '' !== $email && ! is_email( $email ) ) {
			add_settings_error( self::OPTION, 'notify_email', __( 'The notification email is not a valid address; the previous one is kept.', 'dropoff-files' ) );
			$email = $old['notify_email'];
		}

		return array(
			'max_files'           => self::clamp( $input['max_files'] ?? null, 1, 100000, $old['max_files'] ),
			'max_gb'              => self::clamp( $input['max_gb'] ?? null, 1, 1000, $old['max_gb'] ),
			'disk_cap_gb'         => self::clamp( $input['disk_cap_gb'] ?? null, 1, 1000, $old['disk_cap_gb'] ),
			'notify_email'        => sanitize_email( $email ),
			'delete_on_uninstall' => ! empty( $input['delete_on_uninstall'] ),
		);
	}

	private static function clamp( $value, int $min, int $max, int $fallback ): int {
		return is_numeric( $value ) ? min( $max, max( $min, (int) $value ) ) : $fallback;
	}

	public function render_page(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$s    = self::get();
		$name = self::OPTION;
		$used = Dropoff_Files_Storage::disk_usage();
		?>
		<div class="wrap">
			<h1><?php esc_html_e( 'DropOff Files settings', 'dropoff-files' ); ?></h1>
			<?php settings_errors(); // Outside Settings → *, WordPress does not print them itself. ?>
			<?php $msg = isset( $_GET['dropoff_files_msg'] ) ? sanitize_key( $_GET['dropoff_files_msg'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification ?>
			<?php if ( '' !== $msg ) : ?>
				<div class="notice notice-success is-dismissible"><p><?php 'zips' === $msg ? esc_html_e( 'Every ZIP was deleted. Uploaded files are untouched.', 'dropoff-files' ) : esc_html_e( 'Disk usage recalculated.', 'dropoff-files' ); ?></p></div>
			<?php endif; ?>

			<form method="post" action="options.php">
				<?php settings_fields( self::OPTION ); ?>
				<h2><?php esc_html_e( 'Limits', 'dropoff-files' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dof-max-files"><?php esc_html_e( 'Files per uploader', 'dropoff-files' ); ?></label></th>
						<td><input type="number" min="1" id="dof-max-files" name="<?php echo esc_attr( $name ); ?>[max_files]" value="<?php echo (int) $s['max_files']; ?>" class="small-text">
							<p class="description"><?php esc_html_e( 'Maximum number of files one browser can upload to one drop-off.', 'dropoff-files' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="dof-max-gb"><?php esc_html_e( 'Size per uploader', 'dropoff-files' ); ?></label></th>
						<td><input type="number" min="1" id="dof-max-gb" name="<?php echo esc_attr( $name ); ?>[max_gb]" value="<?php echo (int) $s['max_gb']; ?>" class="small-text"> GB
							<p class="description"><?php esc_html_e( 'Maximum total size one browser can upload to one drop-off.', 'dropoff-files' ); ?></p></td>
					</tr>
					<tr>
						<th scope="row"><label for="dof-disk-cap"><?php esc_html_e( 'Disk cap', 'dropoff-files' ); ?></label></th>
						<td><input type="number" min="1" id="dof-disk-cap" name="<?php echo esc_attr( $name ); ?>[disk_cap_gb]" value="<?php echo (int) $s['disk_cap_gb']; ?>" class="small-text"> GB
							<p class="description"><?php esc_html_e( 'Uploads to every drop-off are refused once the plugin stores this much.', 'dropoff-files' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Notifications', 'dropoff-files' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="dof-email"><?php esc_html_e( 'Notification email', 'dropoff-files' ); ?></label></th>
						<td><input type="email" id="dof-email" name="<?php echo esc_attr( $name ); ?>[notify_email]" value="<?php echo esc_attr( $s['notify_email'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( (string) get_option( 'admin_email' ) ); ?>">
							<p class="description"><?php esc_html_e( 'Empty: the WordPress admin email.', 'dropoff-files' ); ?></p></td>
					</tr>
				</table>

				<h2><?php esc_html_e( 'Uninstall', 'dropoff-files' ); ?></h2>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><?php esc_html_e( 'Delete data on uninstall', 'dropoff-files' ); ?></th>
						<td><label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[delete_on_uninstall]" value="1" <?php checked( $s['delete_on_uninstall'] ); ?>>
							<?php esc_html_e( 'When the plugin is deleted, also delete every drop-off, uploaded file, comment and setting.', 'dropoff-files' ); ?></label>
							<p class="description"><?php esc_html_e( 'Unchecked: deleting the plugin keeps all data, and reinstalling it finds everything again. Deactivating never deletes anything.', 'dropoff-files' ); ?></p></td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>

			<h2><?php esc_html_e( 'Disk usage', 'dropoff-files' ); ?></h2>
			<p>
				<?php
				printf(
					/* translators: 1: size used such as 12.3 GB, 2: disk cap such as 30 GB */
					esc_html__( 'Space used by DropOff Files (uploads, partial uploads and ZIPs): %1$s of %2$s.', 'dropoff-files' ),
					'<strong>' . esc_html( size_format( $used, 1 ) ) . '</strong>',
					esc_html( size_format( $s['disk_cap_gb'] * GB_IN_BYTES ) )
				);
				?>
			</p>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="dropoff_files_refresh_usage">
				<?php wp_nonce_field( 'dropoff_files_refresh_usage' ); ?>
				<?php submit_button( __( 'Recalculate', 'dropoff-files' ), 'secondary', 'submit', false ); ?>
			</form>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" onsubmit="return confirm( this.dataset.confirm );" data-confirm="<?php esc_attr_e( 'Delete every ZIP of every drop-off? Uploaded files are not touched; ZIPs can be built again.', 'dropoff-files' ); ?>">
				<input type="hidden" name="action" value="dropoff_files_clear_zips">
				<?php wp_nonce_field( 'dropoff_files_clear_zips' ); ?>
				<p><?php submit_button( __( 'Clear all ZIPs', 'dropoff-files' ), 'delete', 'submit', false ); ?></p>
			</form>

			<?php Dropoff_Files_Updater::render_section(); ?>
		</div>
		<?php
	}

	public function handle_refresh_usage(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dropoff-files' ), 403 );
		}
		check_admin_referer( 'dropoff_files_refresh_usage' );
		Dropoff_Files_Storage::disk_usage( true );
		self::back( 'usage' );
	}

	/** Deletes the ZIPs of every drop-off, whatever its status, to free disk space. */
	public function handle_clear_zips(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'You are not allowed to do this.', 'dropoff-files' ), 403 );
		}
		check_admin_referer( 'dropoff_files_clear_zips' );
		$ids = get_posts(
			array(
				'post_type'   => Dropoff_Files_Post_Type::POST_TYPE,
				'post_status' => 'any',
				'numberposts' => -1,
				'fields'      => 'ids',
			)
		);
		foreach ( $ids as $id ) {
			Dropoff_Files_Zip::delete_all( (int) $id );
		}
		Dropoff_Files_Storage::disk_usage( true );
		self::back( 'zips' );
	}

	private static function back( string $msg ): never {
		wp_safe_redirect(
			add_query_arg(
				array(
					'post_type'         => Dropoff_Files_Post_Type::POST_TYPE,
					'page'              => self::PAGE,
					'dropoff_files_msg' => $msg,
				),
				admin_url( 'edit.php' )
			)
		);
		exit;
	}
}
