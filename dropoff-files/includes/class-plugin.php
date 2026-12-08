<?php
/**
 * Bootstrap: wires every component to WordPress hooks.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Plugin {

	private static ?Dropoff_Files_Plugin $instance = null;

	public static function instance(): Dropoff_Files_Plugin {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	private function __construct() {
		add_action( 'plugins_loaded', array( 'Dropoff_Files_Activator', 'maybe_upgrade' ) );

		( new Dropoff_Files_Post_Type() )->register_hooks();
		( new Dropoff_Files_Router() )->register_hooks();
		// Not admin only: uploads and comments on the public page invalidate ZIPs.
		( new Dropoff_Files_Zip() )->register_hooks();
		// Not admin only: automatic updates run from WordPress's scheduled tasks.
		( new Dropoff_Files_Updater() )->register_hooks();
		// Box, uploads and saving of the falling decoration (saving runs wherever a drop-off is saved).
		( new Dropoff_Files_Decoration() )->register_hooks();

		if ( is_admin() ) {
			( new Dropoff_Files_Settings() )->register_hooks();
			( new Dropoff_Files_Admin() )->register_hooks();
			add_action( 'admin_init', array( 'Dropoff_Files_Files', 'maybe_cleanup' ) );
			add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin_assets' ) );
			add_action( 'admin_bar_menu', array( $this, 'admin_bar_version' ), 5 );
		}
	}

	/** Drop-off screens and the plugin's settings. */
	private static function is_plugin_screen(): bool {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen && ( Dropoff_Files_Post_Type::POST_TYPE === $screen->post_type || str_ends_with( $screen->id, Dropoff_Files_Settings::PAGE ) );
	}

	/**
	 * "DropOff Files v0.5" at the top right of the admin bar, on the plugin's screens.
	 */
	public function admin_bar_version( WP_Admin_Bar $bar ): void {
		if ( ! self::is_plugin_screen() ) {
			return;
		}
		$bar->add_node(
			array(
				'parent' => 'top-secondary',
				'id'     => 'dropoff-files-version',
				'title'  => esc_html( 'DropOff Files v' . DROPOFF_FILES_VERSION ),
				'meta'   => array( 'title' => __( 'Installed version of the DropOff Files plugin', 'dropoff-files' ) ),
			)
		);
		// A small menu: the last update check, and "Check for updates now".
		$bar->add_node(
			array(
				'parent' => 'dropoff-files-version',
				'id'     => 'dropoff-files-update-state',
				'title'  => esc_html( Dropoff_Files_Updater::state_text() ),
				'href'   => Dropoff_Files_Updater::newer() ? admin_url( 'plugins.php' ) : false,
			)
		);
		// Installs the update and comes back to the same screen.
		if ( Dropoff_Files_Updater::newer() && current_user_can( 'update_plugins' ) ) {
			$bar->add_node(
				array(
					'parent' => 'dropoff-files-version',
					'id'     => 'dropoff-files-update-now',
					'title'  => esc_html__( 'Update now', 'dropoff-files' ),
					'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=dropoff_files_update_now' ), 'dropoff_files_update_now' ),
				)
			);
		}
		$bar->add_node(
			array(
				'parent' => 'dropoff-files-version',
				'id'     => 'dropoff-files-update-check',
				'title'  => esc_html__( 'Check for updates now', 'dropoff-files' ),
				'href'   => wp_nonce_url( admin_url( 'admin-post.php?action=dropoff_files_check_updates' ), 'dropoff_files_check_updates' ),
			)
		);
	}

	/**
	 * Admin JS only on the drop-off edit screen.
	 */
	public function enqueue_admin_assets(): void {
		$screen = get_current_screen();
		if ( ! $screen || Dropoff_Files_Post_Type::POST_TYPE !== $screen->post_type || 'post' !== $screen->base ) {
			return;
		}
		// WordPress's own "Password protected" visibility would be confused with the drop-off password.
		add_action( 'admin_head', static fn() => print '<style>#visibility{display:none}</style>' );
		wp_enqueue_style( 'dropoff-files-admin', DROPOFF_FILES_URL . 'assets/admin/admin.css', array(), DROPOFF_FILES_VERSION );
		wp_enqueue_script( 'dropoff-files-viewer', DROPOFF_FILES_URL . 'assets/public/viewer.js', array(), DROPOFF_FILES_VERSION, true );
		wp_enqueue_script( 'dropoff-files-admin', DROPOFF_FILES_URL . 'assets/admin/admin.js', array( 'dropoff-files-viewer' ), DROPOFF_FILES_VERSION, true );
		wp_enqueue_script( 'dropoff-files-reframe', DROPOFF_FILES_URL . 'assets/admin/reframe.js', array(), DROPOFF_FILES_VERSION, true );
		wp_localize_script(
			'dropoff-files-reframe',
			'dropoffFilesReframe',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'title'         => __( 'Frame the round image', 'dropoff-files' ),
					'hint'          => __( 'Drag to move, use the slider or the mouse wheel to zoom.', 'dropoff-files' ),
					'zoom'          => __( 'Zoom', 'dropoff-files' ),
					'save'          => __( 'Save', 'dropoff-files' ),
					'cancel'        => __( 'Cancel', 'dropoff-files' ),
					'saving'        => __( 'Saving…', 'dropoff-files' ),
					'saved'         => __( 'Saved. It shows on the page right away.', 'dropoff-files' ),
					'savedPickMode' => __( 'Saved. Choose "Round image" or "Both", then Update, to show it on the page.', 'dropoff-files' ),
					'unreadable'    => __( 'This image cannot be read. Choose a JPEG, PNG or WebP.', 'dropoff-files' ),
					'confirmRemove' => __( 'Remove the round image?', 'dropoff-files' ),
					'error'         => __( 'Something went wrong. Please reload the page and try again.', 'dropoff-files' ),
				),
			)
		);
		wp_localize_script(
			'dropoff-files-admin',
			'dropoffFilesAdmin',
			array(
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'i18n'    => array(
					'copied'            => __( 'Copied', 'dropoff-files' ),
					'copyFailed'        => __( 'Copy failed, select the link manually.', 'dropoff-files' ),
					'confirmRegenerate' => __( 'Regenerate the secret link? The current link and every personal link will stop working immediately. Files and uploaders are kept.', 'dropoff-files' ),
					'error'             => __( 'Something went wrong. Please reload the page and try again.', 'dropoff-files' ),
					'building'          => __( 'Building… keep this page open.', 'dropoff-files' ),
					'waiting'           => __( 'Another build of this ZIP is running, waiting…', 'dropoff-files' ),
					'confirmZip'        => __( 'Delete this ZIP? It can be built again at any time.', 'dropoff-files' ),
					'picture'           => __( 'Picture', 'dropoff-files' ),
					'previous'          => __( 'Previous picture', 'dropoff-files' ),
					'next'              => __( 'Next picture', 'dropoff-files' ),
					'close'             => __( 'Close', 'dropoff-files' ),
				),
			)
		);
	}
}
