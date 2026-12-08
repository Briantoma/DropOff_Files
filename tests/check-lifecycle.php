<?php
/**
 * Phase 1 lifecycle check, run against a local WordPress where wp-content/plugins/dropoff-files
 * is a symlink to this repo's dropoff-files folder:
 *
 *   php tests/check-lifecycle.php "/path/to/site/app/public"
 *
 * Activates, creates drop-offs, regenerates a link, deactivates/reactivates, deletes a drop-off,
 * runs uninstall.php with the box off then on, and leaves the plugin freshly activated.
 * Writes and deletes test data in that site's database: never run it on production.
 */

$root = rtrim( $argv[1] ?? '', '/' );
if ( ! is_file( $root . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage: php tests/check-lifecycle.php /path/to/wordpress\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require $root . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

const PLUGIN = 'dropoff-files/dropoff-files.php';
$fails = 0;
function check( bool $ok, string $what ): void {
	global $fails;
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $what . "\n";
	$fails += $ok ? 0 : 1;
}
function table_exists( string $table ): bool {
	global $wpdb;
	return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
}
function columns( string $table ): array {
	global $wpdb;
	return $wpdb->get_col( "SHOW COLUMNS FROM {$table}" ); // phpcs:ignore
}
function count_rows( string $table, int $dropoff_id ): int {
	global $wpdb;
	return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE dropoff_id = %d", $dropoff_id ) ); // phpcs:ignore
}
/** Saves a drop-off through the real edit form path (nonce + $_POST + save_post). */
function save_form( int $id, array $fields, string $status = 'publish' ): void {
	$_POST = array(
		Dropoff_Files_Post_Type::NONCE => wp_create_nonce( 'dropoff_files_save_' . $id ),
		'dropoff_files'                => $fields,
	);
	wp_update_post( array( 'ID' => $id, 'post_status' => $status ) );
	$_POST = array();
}
function add_uploader_with_file( int $dropoff_id, string $token ): void {
	global $wpdb;
	$now = current_time( 'mysql', true );
	$wpdb->insert( Dropoff_Files_Activator::uploaders_table(), array( 'dropoff_id' => $dropoff_id, 'key_hash' => hash( 'sha256', wp_generate_password( 22, false ) ), 'name' => 'Marie', 'comment' => '', 'created_at' => $now, 'updated_at' => $now ) );
	$uid = (int) $wpdb->insert_id;
	$wpdb->insert( Dropoff_Files_Activator::files_table(), array( 'dropoff_id' => $dropoff_id, 'uploader_id' => $uid, 'original_name' => 'a.jpg', 'stored_name' => 'a.jpg', 'size' => 3, 'status' => 'ready', 'created_at' => $now, 'updated_at' => $now ) );
	wp_mkdir_p( Dropoff_Files_Storage::dropoff_dir( $token ) . '/' . $uid );
	file_put_contents( Dropoff_Files_Storage::dropoff_dir( $token ) . '/' . $uid . '/a.jpg', 'abc' );
}

wp_set_current_user( 1 );
check( current_user_can( 'manage_options' ), 'user 1 is an administrator' );

echo "Activation\n";
if ( is_plugin_active( PLUGIN ) ) {
	deactivate_plugins( PLUGIN );
}
delete_option( 'dropoff_files_settings' ); // Checks the defaults; the uninstall below wipes everything anyway.
$result = activate_plugin( PLUGIN );
check( null === $result, 'activate_plugin() succeeds' . ( is_wp_error( $result ) ? ': ' . $result->get_error_message() : '' ) );
check( DROPOFF_FILES_DB_VERSION === get_option( 'dropoff_files_db_version' ), 'db version stored' );
$files_table     = Dropoff_Files_Activator::files_table();
$uploaders_table = Dropoff_Files_Activator::uploaders_table();
check( table_exists( $files_table ) && table_exists( $uploaders_table ), 'both tables exist' );
check( array() === array_diff( array( 'id', 'dropoff_id', 'uploader_id', 'original_name', 'stored_name', 'mime', 'kind', 'size', 'crc32', 'comment', 'status', 'created_at', 'updated_at' ), columns( $files_table ) ), 'files table columns' );
check( array() === array_diff( array( 'id', 'dropoff_id', 'key_hash', 'name', 'comment', 'last_notified', 'created_at', 'updated_at' ), columns( $uploaders_table ) ), 'uploaders table columns' );
check( 200 === Dropoff_Files_Settings::get()['max_files'] && 10 === Dropoff_Files_Settings::get()['max_gb'] && 30 === Dropoff_Files_Settings::get()['disk_cap_gb'], 'default limits 200 files / 10 GB / 30 GB' );
check( get_option( 'admin_email' ) === Dropoff_Files_Settings::notify_email(), 'notification email defaults to the admin email' );
$base  = Dropoff_Files_Storage::base_dir();
$files = Dropoff_Files_Storage::files_dir();
check( Dropoff_Files_Storage::is_valid_token( basename( $files ) ), 'private folder has a random name' );
check( str_contains( (string) file_get_contents( $base . '/.htaccess' ), 'Options -Indexes' ), 'base .htaccess: no listing' );
check( "# DropOff Files - generated file, do not edit.\nRequire all denied\n" === file_get_contents( $files . '/.htaccess' ), 'private folder .htaccess denies all' );
check( is_dir( Dropoff_Files_Storage::tmp_dir() ), 'temp folder exists' );

echo "Drop-off\n";
$id = wp_insert_post( array( 'post_type' => Dropoff_Files_Post_Type::POST_TYPE, 'post_title' => 'Lifecycle test', 'post_status' => 'draft' ) );
$token = Dropoff_Files_Post_Type::get( $id, 'token' );
check( 1 === preg_match( '/^[A-Za-z0-9_-]{22}$/', $token ), 'token assigned on save (22 chars)' );
check( is_dir( Dropoff_Files_Storage::dropoff_dir( $token ) ), 'drop-off folder created' );
check( $id === Dropoff_Files_Post_Type::find_by_token( $token ), 'find_by_token finds it' );
check( ! Dropoff_Files_Post_Type::is_open( $id ), 'a draft is closed' );
save_form( $id, array( 'intro' => "Line 1\nLine 2 <b>x</b>", 'status' => 'open', 'password' => ' s3cret ' ) );
check( Dropoff_Files_Post_Type::is_open( $id ), 'published + Open is open' );
check( "Line 1\nLine 2 x" === Dropoff_Files_Post_Type::get( $id, 'intro' ), 'intro kept as plain text with line breaks' );
check( 's3cret' === Dropoff_Files_Post_Type::saved_password( $id ) && Dropoff_Files_Post_Type::check_password( $id, 's3cret' ), 'password hashed, readable again by the admin' );
check( ! str_contains( (string) get_post_meta( $id, '_dropoff_files_password_sealed', true ), 's3cret' ), 'password not stored in clear' );
save_form( $id, array( 'intro' => '', 'status' => 'closed', 'password' => '' ) );
check( ! Dropoff_Files_Post_Type::is_open( $id ) && ! Dropoff_Files_Post_Type::has_password( $id ), 'Closed and password removed' );
$visible = get_posts( array( 'post_type' => 'any', 's' => 'Lifecycle test', 'fields' => 'ids' ) );
check( ! in_array( $id, $visible, true ), 'not found by the public search' );

echo "Regenerate\n";
add_uploader_with_file( $id, $token );
$new = Dropoff_Files_Post_Type::regenerate_token( $id );
check( '' !== $new && $new !== $token, 'new token' );
check( 0 === Dropoff_Files_Post_Type::find_by_token( $token ) && $id === Dropoff_Files_Post_Type::find_by_token( $new ), 'old token no longer resolves' );
check( ! file_exists( Dropoff_Files_Storage::dropoff_dir( $token ) ), 'old folder gone' );
check( 1 === count( glob( Dropoff_Files_Storage::dropoff_dir( $new ) . '/*/a.jpg' ) ), 'uploader folder and file moved with it' );
check( 1 === count_rows( $uploaders_table, $id ) && 1 === count_rows( $files_table, $id ), 'uploader and file rows kept' );

echo "Deactivate / reactivate\n";
deactivate_plugins( PLUGIN );
check( ! is_plugin_active( PLUGIN ), 'deactivated' );
check( table_exists( $files_table ) && 1 === count_rows( $files_table, $id ) && is_file( glob( Dropoff_Files_Storage::dropoff_dir( $new ) . '/*/a.jpg' )[0] ?? '' ), 'data kept while inactive' );
activate_plugin( PLUGIN );
check( $new === Dropoff_Files_Post_Type::get( $id, 'token' ) && 1 === count_rows( $files_table, $id ) && $files === Dropoff_Files_Storage::files_dir(), 'reactivated: nothing lost, same private folder' );

echo "Permanent delete\n";
$id2    = wp_insert_post( array( 'post_type' => Dropoff_Files_Post_Type::POST_TYPE, 'post_title' => 'Delete test', 'post_status' => 'publish' ) );
$token2 = Dropoff_Files_Post_Type::get( $id2, 'token' );
add_uploader_with_file( $id2, $token2 );
wp_trash_post( $id2 );
check( is_dir( Dropoff_Files_Storage::dropoff_dir( $token2 ) ) && 1 === count_rows( $files_table, $id2 ), 'trash keeps files and rows' );
wp_delete_post( $id2, true );
check( ! file_exists( Dropoff_Files_Storage::dropoff_dir( $token2 ) ) && 0 === count_rows( $files_table, $id2 ) && 0 === count_rows( $uploaders_table, $id2 ), 'delete removes folder and rows' );
check( 1 === count_rows( $files_table, $id ), 'other drop-off untouched' );

echo "Uninstall\n";
deactivate_plugins( PLUGIN );
define( 'WP_UNINSTALL_PLUGIN', PLUGIN );
include WP_PLUGIN_DIR . '/dropoff-files/uninstall.php';
check( table_exists( $files_table ) && null !== get_post( $id ) && is_dir( $base ), 'box unchecked: everything kept' );
$settings                        = get_option( 'dropoff_files_settings' );
$settings['delete_on_uninstall'] = true;
update_option( 'dropoff_files_settings', $settings );
include WP_PLUGIN_DIR . '/dropoff-files/uninstall.php';
wp_cache_flush();
global $wpdb;
check( ! table_exists( $files_table ) && ! table_exists( $uploaders_table ), 'box checked: tables dropped' );
check( null === get_post( $id ), 'drop-offs deleted' );
check( 0 === (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE '%dropoff\\_files%'" ), 'options and transients deleted' ); // phpcs:ignore
check( ! file_exists( $base ), 'uploads/dropoff-files deleted' );

echo "Fresh activation for manual checks\n";
$result = activate_plugin( PLUGIN );
check( null === $result && table_exists( $files_table ), 'active again, empty' );

echo $fails ? "\n{$fails} check(s) failed.\n" : "\nAll checks passed.\n";
exit( $fails ? 1 : 0 );
