<?php
/**
 * Plugin Name:       DropOff Files
 * Description:       Secret drop-off pages where invited people upload images and videos; each sees only their own files.
 * Version:           0.13
 * Requires at least: 6.5
 * Requires PHP:      8.2
 * Author:            Briantoma
 * Plugin URI:        https://github.com/Briantoma/DropOff_Files
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       dropoff-files
 */

defined( 'ABSPATH' ) || exit;

define( 'DROPOFF_FILES_VERSION', '0.13' );
define( 'DROPOFF_FILES_DB_VERSION', '4' );
define( 'DROPOFF_FILES_FILE', __FILE__ );
define( 'DROPOFF_FILES_DIR', plugin_dir_path( __FILE__ ) );
define( 'DROPOFF_FILES_URL', plugin_dir_url( __FILE__ ) );

require_once DROPOFF_FILES_DIR . 'includes/class-storage.php';
require_once DROPOFF_FILES_DIR . 'includes/class-settings.php';
require_once DROPOFF_FILES_DIR . 'includes/class-activator.php';
require_once DROPOFF_FILES_DIR . 'includes/class-post-type.php';
require_once DROPOFF_FILES_DIR . 'includes/class-uploaders.php';
require_once DROPOFF_FILES_DIR . 'includes/class-files.php';
require_once DROPOFF_FILES_DIR . 'includes/class-upload.php';
require_once DROPOFF_FILES_DIR . 'includes/class-router.php';
require_once DROPOFF_FILES_DIR . 'includes/class-zip.php';
require_once DROPOFF_FILES_DIR . 'includes/class-notify.php';
require_once DROPOFF_FILES_DIR . 'includes/class-decoration.php';
require_once DROPOFF_FILES_DIR . 'includes/class-updater.php';
require_once DROPOFF_FILES_DIR . 'includes/class-admin.php';
require_once DROPOFF_FILES_DIR . 'includes/class-plugin.php';

register_activation_hook( __FILE__, array( 'Dropoff_Files_Activator', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Dropoff_Files_Activator', 'deactivate' ) );

Dropoff_Files_Plugin::instance();
