<?php
/**
 * 0.10 admin tools: grid thumbnails, Rename to comment, Clear all ZIPs, View gallery link.
 *
 *   php tests/check-admin-tools.php "/path/to/site/app/public" /path/to/samples
 */

require __DIR__ . '/bootstrap.php';

$samples = rtrim( $argv[2] ?? '', '/' );
$admin   = admin_cookies();
$d       = make_dropoff( 'Admin tools test', 'publish', array() );
$url     = Dropoff_Files_Post_Type::page_url( $d );
$anna    = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Anna' ) )[1] );
$photo   = upload( $url, $anna, "$samples/s.jpg", 'photo.jpg' )[2];
$other   = upload( $url, $anna, "$samples/s.jpg", 'other.jpg' )[2];
$png     = upload( $url, $anna, "$samples/s.png", 'pic.png' )[2];
$hash    = hash_file( 'sha256', "$samples/s.jpg" );

function admin_action( string $action, int $id, array $extra = array() ): string {
	return add_query_arg( $extra + array( 'action' => 'dropoff_files_' . $action, 'file' => $id, '_wpnonce' => wp_create_nonce( 'dropoff_files_' . $action . '_' . $id ) ), admin_url( 'admin-post.php' ) );
}
function row( int $id ): object {
	wp_cache_flush();
	return Dropoff_Files_Files::get( $id );
}

echo "Thumbnails\n";
[ , , $edit ] = req( admin_url( 'post.php?post=' . $d . '&action=edit' ), $admin );
check( 3 === substr_count( $edit, 'thumb=1' ), 'the grid asks for thumbnails' );
check( str_contains( $edit, 'View gallery' ) && str_contains( $edit, 'href="' . esc_url( $url ) . '" target="_blank"' ), '"View gallery" opens the drop-off page' );
foreach ( array( $photo => 'JPEG', $png => 'PNG' ) as $id => $type ) {
	[ $status, $headers, $body ] = req( admin_action( 'preview', $id, array( 'thumb' => 1 ) ), $admin );
	$size = getimagesizefromstring( $body );
	check( 200 === $status && 'image/jpeg' === ( $headers['content-type'][0] ?? '' ) && $size && 400 === max( $size[0], $size[1] ), "$type thumbnail: a JPEG of 400 px (" . strlen( $body ) . ' bytes)' );
}
$thumb = Dropoff_Files_Files::thumb_path( row( $photo ) );
check( is_file( $thumb ), 'kept for the next view' );
[ , , $full ] = req( admin_action( 'preview', $photo ), $admin );
check( hash( 'sha256', $full ) === $hash && hash_file( 'sha256', Dropoff_Files_Files::abs_path( row( $photo ) ) ) === $hash, 'without thumb=1 the original; original unchanged' );
check( ! in_array( req( admin_action( 'preview', $photo, array( 'thumb' => 1 ) ) )[0], array( 200, 302 ), true ), 'not served without the admin session' );

echo "Rename to comment\n";
act( $url, $anna, 'comment', array( 'id' => $photo, 'comment' => "Stage left: take 2?\nsecond line" ) );
act( $url, $anna, 'comment', array( 'id' => $other, 'comment' => 'Stage left take 2' ) );
do {
	$s = Dropoff_Files_Zip::step( $d, 'all' );
} while ( 'ready' !== $s['status'] );
[ $status ] = req( admin_action( 'rename_file', $photo ), $admin );
$r = row( $photo );
check( 302 === $status && 'Stage left take 2.jpg' === $r->stored_name, 'renamed after the first line, forbidden characters dropped: ' . $r->stored_name );
check( hash_file( 'sha256', Dropoff_Files_Files::abs_path( $r ) ) === $hash && ! is_file( dirname( Dropoff_Files_Files::abs_path( $r ) ) . '/photo.jpg' ), 'same bytes under the new name, old name gone' );
check( is_file( $thumb ), 'thumbnail kept (named by file id)' );
check( 'none' === Dropoff_Files_Zip::state( $d, 'all' )['status'], 'ZIP invalidated' );
req( admin_action( 'rename_file', $other ), $admin );
check( 'Stage left take 2 (2).jpg' === row( $other )->stored_name, 'same name taken: ' . row( $other )->stored_name );
[ , , $page ] = req( $url, $anna );
check( str_contains( $page, 'Stage left take 2 (2).jpg' ), 'the uploader sees the new names' );
act( $url, $anna, 'comment', array( 'id' => $png, 'comment' => 'evil.php' ) );
[ $status ] = req( admin_action( 'rename_file', $png ), $admin );
check( 400 === $status && 'pic.png' === row( $png )->stored_name, 'a comment like "evil.php" is refused' );
act( $url, $anna, 'comment', array( 'id' => $png, 'comment' => '' ) );
check( 400 === req( admin_action( 'rename_file', $png ), $admin )[0], 'no comment: refused' );
act( $url, $anna, 'comment', array( 'id' => $png, 'comment' => 'Nope' ) );
req( admin_action( 'rename_file', $png ) );
check( 'pic.png' === row( $png )->stored_name, 'not without the admin session' );

echo "Delete keeps no thumbnail\n";
req( admin_action( 'delete_file', $photo ), $admin );
clearstatcache();
check( ! is_file( $thumb ), 'thumbnail deleted with its file' );

echo "Clear all ZIPs\n";
do {
	$s = Dropoff_Files_Zip::step( $d, 'all' );
} while ( 'ready' !== $s['status'] );
[ $status, $headers ] = req( admin_url( 'admin-post.php' ), $admin, array( 'action' => 'dropoff_files_clear_zips', '_wpnonce' => wp_create_nonce( 'dropoff_files_clear_zips' ) ) );
wp_cache_flush();
check( 302 === $status && str_contains( $headers['location'][0] ?? '', 'dropoff_files_msg=zips' ), 'done, with its notice' );
check( 'none' === Dropoff_Files_Zip::state( $d, 'all' )['status'] && 3 - 1 === count( Dropoff_Files_Files::for_uploader( (int) row( $other )->uploader_id ) ), 'ZIP gone, uploads kept' );
do {
	$s = Dropoff_Files_Zip::step( $d, 'all' );
} while ( 'ready' !== $s['status'] );
req( admin_url( 'admin-post.php' ), array(), array( 'action' => 'dropoff_files_clear_zips', '_wpnonce' => wp_create_nonce( 'dropoff_files_clear_zips' ) ) );
wp_cache_flush();
check( 'none' !== Dropoff_Files_Zip::state( $d, 'all' )['status'], 'not without the admin session' );

echo "Rename all to comment (one person)\n";
$bob = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Bob' ) )[1] );
$ids = array();
foreach ( array( 'b1.jpg' => 'Sunset', 'b2.jpg' => 'Sunset', 'b3.jpg' => '', 'b4.jpg' => 'evil.php' ) as $n => $comment ) {
	$ids[ $n ] = upload( $url, $bob, "$samples/s.jpg", $n )[2];
	act( $url, $bob, 'comment', array( 'id' => $ids[ $n ], 'comment' => $comment ) );
}
$bob_id = (int) row( $ids['b1.jpg'] )->uploader_id;
do {
	$s = Dropoff_Files_Zip::step( $d, 'u' . $bob_id );
} while ( 'ready' !== $s['status'] );
$rename_all = static fn() => add_query_arg( array( 'action' => 'dropoff_files_rename_uploader', 'uploader' => $bob_id, '_wpnonce' => wp_create_nonce( 'dropoff_files_rename_uploader_' . $bob_id ) ), admin_url( 'admin-post.php' ) );
[ , , $edit ] = req( admin_url( 'post.php?post=' . $d . '&action=edit' ), $admin );
check( str_contains( $edit, 'Rename 3 files of Bob after their comments?' ), 'link offered with the count of commented files' );
req( $rename_all() );
check( 'b1.jpg' === row( $ids['b1.jpg'] )->stored_name, 'nothing without the admin session' );
[ $status ] = req( $rename_all(), $admin );
$names = array_map( static fn( $id ) => row( $id )->stored_name, $ids );
check( 302 === $status && array( 'b1.jpg' => 'Sunset.jpg', 'b2.jpg' => 'Sunset (2).jpg', 'b3.jpg' => 'b3.jpg', 'b4.jpg' => 'b4.jpg' ) === $names, 'oldest keeps the plain name, no comment and unsafe comment unchanged: ' . implode( ', ', $names ) );
wp_cache_flush();
$notice = implode( ' ', (array) get_transient( 'dropoff_files_notice_1' ) );
check( str_contains( $notice, '2 files renamed.' ) && str_contains( $notice, 'Skipped: b4.jpg (' ), 'notice: ' . $notice );
clearstatcache();
check( hash_file( 'sha256', Dropoff_Files_Files::abs_path( row( $ids['b2.jpg'] ) ) ) === $hash, 'same bytes under the new name' );
check( 'none' === Dropoff_Files_Zip::state( $d, 'u' . $bob_id )['status'], "the person's ZIP is invalidated" );
delete_transient( 'dropoff_files_notice_1' );
req( $rename_all(), $admin );
wp_cache_flush();
check( $names === array_map( static fn( $id ) => row( $id )->stored_name, $ids ) && str_contains( implode( ' ', (array) get_transient( 'dropoff_files_notice_1' ) ), '0 files renamed.' ), 'again: nothing changes, "(2)" is not bumped' );
delete_transient( 'dropoff_files_notice_1' );

echo "Sort by upload date\n";
[ , , $edit ] = req( admin_url( 'post.php?post=' . $d . '&action=edit' ), $admin );
check( str_contains( $edit, 'class="dof-admin-sort"' ) && str_contains( $edit, 'value="newest"' ) && str_contains( $edit, 'value="oldest"' ), 'Sort by menu: Name, Newest first, Oldest first' );
check( str_contains( $edit, 'data-latest="' . max( $ids ) . '"' ) && str_contains( $edit, 'data-upload="' . $ids['b1.jpg'] . '"' ), "a person's latest upload and each file's upload order are in the page" );

finish();
