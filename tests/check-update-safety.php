<?php
/**
 * Updates never touch uploaded files: everything under wp-content/uploads/dropoff-files/
 * (uploads, ZIPs, round images) has the same content and modification time after what an
 * update runs here: deactivation, reactivation and every database upgrade from version 1.
 * WordPress's upgrader itself only replaces wp-content/plugins/dropoff-files/ (never run on a
 * dev site where that folder is a symlink); the release zip is checked to hold nothing else.
 *
 *   php tests/check-update-safety.php "/path/to/site/app/public" /path/to/samples
 */

require __DIR__ . '/bootstrap.php';

$samples = rtrim( $argv[2] ?? '', '/' );

/** path => sha256 and modification time of every file under the plugin's uploads folder. */
function manifest(): array {
	clearstatcache();
	$out  = array();
	$base = Dropoff_Files_Storage::base_dir();
	foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $base, FilesystemIterator::SKIP_DOTS ) ) as $f ) {
		if ( $f->isFile() ) {
			$out[ substr( $f->getPathname(), strlen( $base ) ) ] = hash_file( 'sha256', $f->getPathname() ) . ' ' . $f->getMTime();
		}
	}
	ksort( $out );
	return $out;
}

function counts(): string {
	global $wpdb;
	return $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Dropoff_Files_Activator::files_table() ) . ' files, ' . $wpdb->get_var( 'SELECT COUNT(*) FROM ' . Dropoff_Files_Activator::uploaders_table() ) . ' uploaders'; // phpcs:ignore
}

// Data of every kind: uploads, a ZIP, a round image.
$d    = make_dropoff( 'Update safety test', 'publish', array() );
$url  = Dropoff_Files_Post_Type::page_url( $d );
$anna = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Anna' ) )[1] );
upload( $url, $anna, "$samples/s.jpg", 'photo.jpg' );
upload( $url, $anna, "$samples/s.mov", 'clip.mov' );
do {
	$s = Dropoff_Files_Zip::step( $d, 'all' );
} while ( 'ready' !== $s['status'] );
$admin = admin_cookies();
req( admin_url( 'admin-ajax.php' ), $admin, array( 'action' => 'dropoff_files_flake_upload', 'post_id' => $d, 'nonce' => wp_create_nonce( 'dropoff_files_flake_' . $d ), 'crop' => '{"cx":0.5,"cy":0.5,"zoom":1}', 'flake' => new CURLFile( "$samples/flake.png" ), 'original' => new CURLFile( "$samples/s.jpg" ) ) );

$before        = manifest();
$rows_before   = counts();
$setting       = get_option( Dropoff_Files_Settings::OPTION );
$has           = static fn( string $part ) => (bool) preg_grep( '#' . preg_quote( $part, '#' ) . '#', array_keys( $before ) );
check( $has( '/photo.jpg' ) && $has( '/clip.mov' ) && $has( '.zip' ) && $has( '/_decoration/flake.png' ), count( $before ) . ' files in the uploads folder before (uploads, ZIP, round image)' );

echo "What an update runs\n";
sleep( 1 ); // Any rewrite would now show in the modification times.
deactivate_plugins( PLUGIN );
activate_plugin( PLUGIN );
update_option( 'dropoff_files_db_version', '1' ); // Every database upgrade runs again…
req( home_url( '/' ) );                          // …on the next page load, as after an update.
req( $url, $anna );
req( admin_url( 'edit.php?post_type=dropoff_files' ), $admin );
wp_cache_flush();
check( DROPOFF_FILES_DB_VERSION === get_option( 'dropoff_files_db_version' ), 'database upgrades ran (version ' . get_option( 'dropoff_files_db_version' ) . ')' );

$after = manifest();
check( $before === $after, 'every file identical, none rewritten, none added or removed (' . count( $after ) . ' files)' );
foreach ( array_keys( array_diff_assoc( $before, $after ) + array_diff_assoc( $after, $before ) ) as $path ) {
	echo "       changed: $path\n";
}
check( $rows_before === counts(), "database rows kept ($rows_before)" );
check( $setting === get_option( Dropoff_Files_Settings::OPTION ), 'settings kept' );

echo "Release zip\n";
$zip = dirname( __DIR__ ) . '/dist/DropOff_Files_v' . DROPOFF_FILES_VERSION . '.zip';
exec( 'unzip -Z1 ' . escapeshellarg( $zip ), $entries );
check( $entries && array() === array_filter( $entries, static fn( $e ) => ! str_starts_with( $e, 'dropoff-files/' ) ), basename( $zip ) . ': only the plugin folder (' . count( $entries ) . ' entries), so an update cannot write anywhere else' );

finish();
