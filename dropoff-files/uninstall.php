<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 * Data is removed only if "Delete data on uninstall" is checked in the settings.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$dropoff_files_settings = get_option( 'dropoff_files_settings', array() );
if ( empty( $dropoff_files_settings['delete_on_uninstall'] ) ) {
	return;
}

global $wpdb;

// Drop-offs and their meta. The plugin (and its delete hook) is not loaded here.
$dropoff_files_ids = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = %s", 'dropoff_files' ) );
foreach ( $dropoff_files_ids as $dropoff_files_id ) {
	wp_delete_post( (int) $dropoff_files_id, true );
}

$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dropoff_files_files" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}dropoff_files_uploaders" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.SchemaChange

// Options, transients (notices, disk usage, the latest GitHub release) and rate-limit counters, all prefixed.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dropoff\\_files\\_%' OR option_name LIKE '\\_transient%dropoff\\_files\\_%' OR option_name LIKE '\\_site\\_transient%dropoff\\_files\\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

// Every file, partial upload and archive lives under uploads/dropoff-files/.
$dropoff_files_dir = trailingslashit( wp_upload_dir( null, false )['basedir'] ) . 'dropoff-files';
if ( is_dir( $dropoff_files_dir ) && ! is_link( $dropoff_files_dir ) ) {
	$dropoff_files_items = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dropoff_files_dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $dropoff_files_items as $dropoff_files_item ) {
		$dropoff_files_item->isDir() && ! $dropoff_files_item->isLink() ? rmdir( $dropoff_files_item->getPathname() ) : unlink( $dropoff_files_item->getPathname() );
	}
	rmdir( $dropoff_files_dir );
}
