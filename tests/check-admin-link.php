<?php
/**
 * 0.9: the admin can copy any person's personal link (their key is kept sealed).
 *
 *   php tests/check-admin-link.php "/path/to/site/app/public" /path/to/samples
 */

require __DIR__ . '/bootstrap.php';

$samples = rtrim( $argv[2] ?? '', '/' );
$admin   = admin_cookies();
$d       = make_dropoff( 'Admin link test', 'publish', array() );
$url     = Dropoff_Files_Post_Type::page_url( $d );
$edit    = admin_url( 'post.php?post=' . $d . '&action=edit' );

/** The links offered by the Files box, by person. */
function copy_links(): array {
	global $edit, $admin;
	[ , , $body ] = req( $edit, $admin );
	preg_match_all( '#data-copy="([^"]+)"#', $body, $m );
	return array( array_map( 'html_entity_decode', $m[1] ), $body );
}

echo "New uploader\n";
$anna = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Anna' ) )[1] );
upload( $url, $anna, "$samples/s.jpg", 'anna.jpg' );
$key = $anna[ Dropoff_Files_Uploaders::key_cookie( $d ) ];
wp_cache_flush();
$row = $wpdb->get_row( 'SELECT * FROM ' . Dropoff_Files_Activator::uploaders_table() . " WHERE name = 'Anna' AND dropoff_id = " . (int) $d ); // phpcs:ignore
check( '' !== $row->key_sealed && ! str_contains( $row->key_sealed, $key ), 'key kept sealed, never in clear' );
[ $links ] = copy_links();
check( array( $url . '?u=' . $key ) === $links, '"Copy personal link" offers Anna\'s link' );
[ $status, $headers ] = req( $links[0] ?? '' );
$device = set_cookies( $headers );
[ , , $body ] = req( $url, $device );
check( 303 === $status && str_contains( $body, 'Uploading as <strong>Anna</strong>' ) && str_contains( $body, 'anna.jpg' ), 'opening it shows the page as Anna, with her files' );

echo "Uploader from before 0.9\n";
$old_key = Dropoff_Files_Storage::generate_token();
$now     = current_time( 'mysql', true );
$wpdb->insert( Dropoff_Files_Activator::uploaders_table(), array( 'dropoff_id' => $d, 'key_hash' => hash( 'sha256', $old_key ), 'name' => 'Old', 'comment' => '', 'created_at' => $now, 'updated_at' => $now ) );
[ $links, $body ] = copy_links();
check( 1 === count( $links ) && str_contains( $body, 'available after this person&#039;s next visit' ), 'no link yet, with the reason' );
req( $url, array( Dropoff_Files_Uploaders::key_cookie( $d ) => $old_key ) );
[ $links ] = copy_links();
check( in_array( $url . '?u=' . $old_key, $links, true ), 'after their next visit, their link can be copied' );

echo "Regenerated link\n";
Dropoff_Files_Post_Type::regenerate_token( $d );
$new_url = Dropoff_Files_Post_Type::page_url( $d );
[ $links ] = copy_links();
check( in_array( $new_url . '?u=' . $key, $links, true ) && ! in_array( $url . '?u=' . $key, $links, true ), 'copied links follow the new secret link' );

echo "Drop-off password unchanged\n";
$locked = make_dropoff( 'Admin link locked', 'publish', array( 'password' => 'pw-sealed' ) );
check( 'pw-sealed' === Dropoff_Files_Post_Type::saved_password( $locked ) && Dropoff_Files_Post_Type::check_password( $locked, 'pw-sealed' ), 'password still sealed and readable (shared seal)' );

finish();
