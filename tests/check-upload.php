<?php
/**
 * Phase 3 upload check: real HTTP requests with real files to a local WordPress.
 *
 *   php tests/check-upload.php "/path/to/site/app/public" /path/to/samples
 *
 * The samples folder holds s.jpg, s.png, s.heic, s.tiff, s.mov and s.mp4 (on macOS:
 * sips -s format heic|tiff|png from a JPEG, avconvert for the MP4).
 * Creates test drop-offs and uploads, then deletes them. Never run it on production.
 */

require __DIR__ . '/bootstrap.php';

$samples = rtrim( $argv[2] ?? '', '/' );
foreach ( array( 'jpg', 'png', 'heic', 'tiff', 'mov', 'mp4' ) as $ext ) {
	if ( ! is_file( "$samples/s.$ext" ) ) {
		fwrite( STDERR, "Missing sample $samples/s.$ext\n" );
		exit( 2 );
	}
}

function row( int $id ): ?object {
	return Dropoff_Files_Files::get( $id );
}

function set_limits( array $changes ): void {
	update_option( Dropoff_Files_Settings::OPTION, $changes + Dropoff_Files_Settings::get() );
}

$saved_settings = get_option( Dropoff_Files_Settings::OPTION );
$d    = make_dropoff( 'Upload test', 'publish', array() );
$url  = Dropoff_Files_Post_Type::page_url( $d );
$anna = array();
$bob  = array();

echo "Before the name\n";
[ $status, $data ] = act( $url, $anna, 'init', array( 'name' => 'a.jpg', 'size' => 10 ) );
check( 400 === $status && str_contains( $data['message'] ?? '', 'name' ), 'no upload without a name' );
$anna = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Anna' ) )[1] );
$bob = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Bob' ) )[1] );

echo "Accepted types, byte for byte\n";
$ids = array();
foreach ( array( 'jpg' => 'Photo é.jpg', 'png' => 'Shot.PNG', 'heic' => 'IMG_1.HEIC', 'tiff' => 'scan.tiff', 'mov' => 'clip.mov', 'mp4' => 'clip.mp4' ) as $ext => $name ) {
	[ $status, $data, $id ] = upload( $url, $anna, "$samples/s.$ext", $name );
	$r     = $id ? row( $id ) : null;
	$same  = $r && hash_file( 'sha256', "$samples/s.$ext" ) === hash_file( 'sha256', Dropoff_Files_Files::abs_path( $r ) );
	$thumb = ! empty( $data['file']['thumb'] );
	check( 200 === $status && $same && 'ready' === $r->status && $thumb === in_array( $ext, array( 'jpg', 'png' ), true ), "$name: stored, checksum identical, " . ( $thumb ? 'thumbnail' : 'icon' ) . ( 200 === $status ? '' : ' — ' . ( $data['message'] ?? json_encode( $data ) ) ) );
	$ids[ $ext ] = $id;
	check( ! $r || hash_file( 'crc32b', "$samples/s.$ext" ) === $r->crc32, "$name: CRC32 stored for the ZIPs" );
}
check( null !== Dropoff_Files_Uploaders::by_key( $d, $anna[ Dropoff_Files_Uploaders::key_cookie( $d ) ] ?? '' ), 'first upload created the uploader (key cookie set)' );
$anna_row = Dropoff_Files_Uploaders::by_key( $d, $anna[ Dropoff_Files_Uploaders::key_cookie( $d ) ] ?? '' );

echo "Same name twice\n";
[ $status, $data, $id2 ] = upload( $url, $anna, "$samples/s.png", 'Photo é.jpg' );
check( 415 === $status, 'a PNG named .jpg is refused (content does not match)' );
[ $status, $data, $id2 ] = upload( $url, $anna, "$samples/s.jpg", 'photo É.JPG' );
check( 200 === $status && 'photo É (2).JPG' === ( $data['file']['name'] ?? '' ), 'same name (any case) saved as "photo É (2).JPG"' );
check( hash_file( 'sha256', "$samples/s.jpg" ) === hash_file( 'sha256', Dropoff_Files_Files::abs_path( row( $ids['jpg'] ) ) ), 'first file intact' );
[ $status, $data ] = upload( $url, $bob, "$samples/s.jpg", 'Photo é.jpg' );
check( 200 === $status && 'Photo é.jpg' === ( $data['file']['name'] ?? '' ), 'another uploader keeps the same name (own folder)' );
$bob_file = (int) ( $data['file']['id'] ?? 0 );

echo "Refused\n";
$evil = sys_get_temp_dir() . '/dropoff-evil.jpg';
file_put_contents( $evil, "<?php echo 'pwned'; ?>\n" . str_repeat( 'x', 2000 ) );
[ $status, $data, $id ] = upload( $url, $anna, $evil, 'evil.jpg' );
check( 415 === $status && null === row( $id ) && ! is_file( Dropoff_Files_Files::part_path( $id ) ), 'PHP renamed .jpg: refused, nothing kept' );
file_put_contents( $evil, '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>' );
[ $status ] = upload( $url, $anna, $evil, 'logo.png' );
check( 415 === $status, 'SVG renamed .png: refused' );
unlink( $evil );
foreach ( array( 'x.php.jpg', 'a.svg', 'run.exe', 'noext', '../up.jpg', '.htaccess' ) as $name ) {
	[ $status ] = act( $url, $anna, 'init', array( 'name' => $name, 'size' => 100 ) );
	check( 415 === $status, "name \"$name\" refused" );
}
[ $status, $data ] = act( $url, $anna, 'init', array( 'name' => 'big.jpg', 'size' => 501 * MB_IN_BYTES ) );
check( 413 === $status && str_contains( $data['message'] ?? '', '500 MB' ), 'image over 500 MB refused' );
[ $status, $data ] = act( $url, $anna, 'init', array( 'name' => 'big.mov', 'size' => 2 * GB_IN_BYTES + 1 ) );
check( 413 === $status && str_contains( $data['message'] ?? '', '2 GB' ), 'video over 2 GB refused' );

echo "Chunk protocol\n";
$bytes = (string) file_get_contents( "$samples/s.jpg" );
[ , $data ] = act( $url, $anna, 'init', array( 'name' => 'resume.jpg', 'size' => strlen( $bytes ) ) );
$id = (int) $data['id'];
[ $status, $data ] = send_chunk( $url, $anna, $id, CHUNK, substr( $bytes, CHUNK, 1000 ) );
check( 409 === $status && 0 === ( $data['offset'] ?? null ), 'out-of-order part: 409 with the real offset' );
send_chunk( $url, $anna, $id, 0, substr( $bytes, 0, CHUNK ) );
[ , $data ] = act( $url, $anna, 'status', array( 'id' => $id ) );
check( CHUNK === ( $data['offset'] ?? null ), 'status gives the bytes received (resume point)' );
[ $status ] = act( $url, $anna, 'complete', array( 'id' => $id ) );
check( 409 === $status, 'complete before the end: 409' );
[ $status ] = send_chunk( $url, $anna, $id, CHUNK, str_repeat( 'x', strlen( $bytes ) ) );
check( 400 === $status, 'part beyond the declared size refused' );
[ $status ] = send_chunk( $url, $bob, $id, CHUNK, substr( $bytes, CHUNK ) );
check( 404 === $status, "another uploader cannot write into Anna's upload" );
send_chunk( $url, $anna, $id, CHUNK, substr( $bytes, CHUNK ) );
[ $status, $data ] = act( $url, $anna, 'complete', array( 'id' => $id ) );
check( 200 === $status && hash( 'sha256', $bytes ) === hash_file( 'sha256', Dropoff_Files_Files::abs_path( row( $id ) ) ), 'resumed upload completes, checksum identical' );

echo "Cancel and cleanup\n";
[ , $data ] = act( $url, $anna, 'init', array( 'name' => 'cancel.jpg', 'size' => strlen( $bytes ) ) );
$id = (int) $data['id'];
send_chunk( $url, $anna, $id, 0, substr( $bytes, 0, CHUNK ) );
[ $status ] = act( $url, $anna, 'cancel', array( 'id' => $id ) );
check( 200 === $status && null === row( $id ) && ! is_file( Dropoff_Files_Files::part_path( $id ) ), 'cancel frees the row and the partial file' );
[ , $data ] = act( $url, $anna, 'init', array( 'name' => 'abandoned.jpg', 'size' => strlen( $bytes ) ) );
$id = (int) $data['id'];
$wpdb->update( Dropoff_Files_Files::table(), array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 2 * DAY_IN_SECONDS ) ), array( 'id' => $id ) );
touch( Dropoff_Files_Files::part_path( $id ), time() - 2 * DAY_IN_SECONDS );
delete_transient( 'dropoff_files_cleanup' );
Dropoff_Files_Files::maybe_cleanup();
check( null === row( $id ) && ! is_file( Dropoff_Files_Files::part_path( $id ) ), 'upload abandoned for a day is cleaned up' );

echo "Only your own files\n";
[ $status, $headers, $body ] = req( add_query_arg( 'file', $ids['jpg'], $url ), $anna );
check( 200 === $status && 'image/jpeg' === ( $headers['content-type'][0] ?? '' ) && hash_file( 'sha256', "$samples/s.jpg" ) === hash( 'sha256', $body ), 'own JPEG served for its thumbnail, identical' );
check( str_contains( implode( ' ', $headers['content-security-policy'] ?? array() ), 'sandbox' ) && 'nosniff' === ( $headers['x-content-type-options'][0] ?? '' ), 'served sandboxed, nosniff' );
foreach ( array( 'Bob' => $bob, 'no cookie' => array() ) as $who => $c ) {
	[ $status ] = req( add_query_arg( 'file', $ids['jpg'], $url ), $c );
	check( 404 === $status, "Anna's file: 404 for $who" );
}
[ $status ] = req( add_query_arg( 'file', $ids['heic'], $url ), $anna );
check( 404 === $status, 'HEIC never served (no preview type)' );
$uploads = wp_upload_dir( null, false );
$direct  = str_replace( $uploads['basedir'], $uploads['baseurl'], Dropoff_Files_Files::abs_path( row( $ids['jpg'] ) ) );
[ $status ] = req( str_replace( basename( $direct ), rawurlencode( basename( $direct ) ), $direct ) );
check( 403 === $status, "direct URL of an uploaded file: $status (Apache .htaccess)" );
$planted = Dropoff_Files_Storage::base_dir() . '/planted.php';
file_put_contents( $planted, '<?php echo "executed";' );
[ $status, , $body ] = req( Dropoff_Files_Storage::base_url() . '/planted.php' );
unlink( $planted );
check( 403 === $status && ! str_contains( $body, 'executed' ), "PHP file in the plugin folder never runs: $status" );
foreach ( array( 'delete', 'comment' ) as $action ) {
	[ $status ] = act( $url, $bob, $action, array( 'id' => $ids['jpg'], 'comment' => 'hacked' ) );
	check( 404 === $status && null !== row( $ids['jpg'] ) && '' === row( $ids['jpg'] )->comment, "Bob cannot $action Anna's file" );
}
[ , , $body ] = req( $url, $bob );
check( ! str_contains( $body, 'scan.tiff' ) && str_contains( $body, 'Photo é.jpg' ) || str_contains( $body, 'Photo é.jpg' ), "Bob's page lists only Bob's files" );
check( ! str_contains( $body, 'scan.tiff' ), "Anna's file names absent from Bob's page" );

echo "Comments\n";
[ $status, $data ] = act( $url, $anna, 'comment', array( 'id' => $ids['jpg'], 'comment' => "Best <b>take</b>\nsecond line" . str_repeat( 'x', 600 ) ) );
check( 200 === $status && str_starts_with( row( $ids['jpg'] )->comment, "Best take\nsecond line" ) && 500 === mb_strlen( row( $ids['jpg'] )->comment ), 'file comment: plain text, 500 characters max' );
[ $status ] = act( $url, $anna, 'general_comment', array( 'comment' => 'Shot on day 2.' ) );
check( 200 === $status && 'Shot on day 2.' === Dropoff_Files_Uploaders::by_key( $d, $anna[ Dropoff_Files_Uploaders::key_cookie( $d ) ] )->comment, 'general comment saved' );
$carl = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Carl' ) )[1] );
[ $status ] = act( $url, $carl, 'general_comment', array( 'comment' => 'x' ) );
check( 403 === $status, 'general comment needs an upload first' );

echo "Personal link on another device\n";
[ , $headers ] = req( $url . '?u=' . $anna[ Dropoff_Files_Uploaders::key_cookie( $d ) ] );
$device2 = set_cookies( $headers );
[ , , $body ] = req( $url, $device2 );
preg_match( '#<script type="application/json" id="dof-data">(.*?)</script>#s', $body, $m );
$page = json_decode( $m[1] ?? '', true );
check( count( Dropoff_Files_Files::for_uploader( (int) $anna_row->id ) ) === count( $page['files'] ?? array() ) && 'Shot on day 2.' === ( $page['general'] ?? '' ), 'same files and general comment on the second device' );

echo "Delete\n";
$path = Dropoff_Files_Files::abs_path( row( $id2 ) );
[ $status ] = act( $url, $device2, 'delete', array( 'id' => $id2 ) );
check( 200 === $status && null === row( $id2 ) && ! is_file( $path ), 'delete removes the file and its row' );

echo "Limits\n";
$count = count( Dropoff_Files_Files::for_uploader( (int) $anna_row->id ) );
set_limits( array( 'max_files' => $count ) );
[ $status, $data ] = act( $url, $anna, 'init', array( 'name' => 'one-more.jpg', 'size' => 100 ) );
check( 413 === $status && str_contains( $data['message'] ?? '', "limit of $count files" ), "files per uploader: \"{$data['message']}\"" );
set_limits( array( 'max_files' => 200, 'max_gb' => 1 ) );
[ $status, $data ] = act( $url, $anna, 'init', array( 'name' => 'long.mov', 'size' => (int) ( 1.5 * GB_IN_BYTES ) ) );
check( 413 === $status && str_contains( $data['message'] ?? '', 'limit of 1 GB' ), "size per uploader: \"{$data['message']}\"" );
set_limits( array( 'max_gb' => 10, 'disk_cap_gb' => 1 ) );
[ $status, $data ] = act( $url, $bob, 'init', array( 'name' => 'long.mov', 'size' => (int) ( 1.5 * GB_IN_BYTES ) ) );
check( 413 === $status && str_contains( $data['message'] ?? '', 'storage space for uploads is full' ), "plugin-wide cap: \"{$data['message']}\"" );
set_limits( array( 'disk_cap_gb' => 30, 'max_gb' => 3 ) );
[ $first, $data ] = act( $url, $anna, 'init', array( 'name' => 'reserved.mov', 'size' => (int) ( 1.9 * GB_IN_BYTES ) ) );
[ $status ] = act( $url, $anna, 'init', array( 'name' => 'second.mov', 'size' => (int) ( 1.9 * GB_IN_BYTES ) ) );
check( 200 === $first && 413 === $status, 'an upload in progress reserves its size' );
act( $url, $anna, 'cancel', array( 'id' => (int) ( $data['id'] ?? 0 ) ) );
update_option( Dropoff_Files_Settings::OPTION, $saved_settings );

echo "Closed, password\n";
$locked = make_dropoff( 'Locked upload test', 'publish', array( 'password' => 'pw' ) );
$none   = array();
[ $status, $data ] = act( Dropoff_Files_Post_Type::page_url( $locked ), $none, 'init', array( 'name' => 'a.jpg', 'size' => 10 ) );
check( 403 === $status && str_contains( $data['message'] ?? '', 'password' ), 'without the password: 403 (JSON)' );
update_post_meta( $d, '_dropoff_files_status', 'closed' );
[ $status ] = act( $url, $anna, 'init', array( 'name' => 'a.jpg', 'size' => 10 ) );
check( 404 === $status, 'closed drop-off: 404' );
[ $status ] = req( add_query_arg( 'file', $ids['jpg'], $url ), $anna );
check( 404 === $status, 'closed drop-off: thumbnails 404 too' );

echo "Deleting the drop-off\n";
$folder = Dropoff_Files_Storage::dropoff_dir( Dropoff_Files_Post_Type::get( $d, 'token' ) );
check( is_dir( $folder . '/' . $anna_row->id ), 'uploader folder exists before' );
finish_check( $folder );

function finish_check( string $folder ): never {
	global $created, $wpdb;
	update_post_meta( $created[0], '_dropoff_files_status', 'open' ); // An upload left in progress.
	[ , $data ] = act( Dropoff_Files_Post_Type::page_url( $created[0] ), $GLOBALS['bob'], 'init', array( 'name' => 'left.jpg', 'size' => 100 ) );
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
	$created = array();
	check( ! file_exists( $folder ), 'deleting the drop-off removed every uploaded file' );
	check( ! is_file( Dropoff_Files_Files::part_path( (int) ( $data['id'] ?? 0 ) ) ), '…and the partial files of its uploads in progress' );
	finish();
}
