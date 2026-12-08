<?php
/**
 * Falling decoration check (0.7): round image upload, reframing, modes, serving.
 *
 *   php tests/check-decoration.php "/path/to/site/app/public" /path/to/samples
 *
 * Samples: s.jpg, flake.png (256 x 256 PNG) and flake300.png (300 x 300 PNG), e.g. made with
 * sips -s format png -z 256 256 s.jpg --out flake.png. Never run it on production.
 */

require __DIR__ . '/bootstrap.php';

$samples = rtrim( $argv[2] ?? '', '/' );
$admin   = admin_cookies();
$ajax    = admin_url( 'admin-ajax.php' );

function flake_upload( int $id, array $cookies, array $files, string $nonce = '' ): array {
	global $ajax;
	$post = array(
		'action'  => 'dropoff_files_flake_upload',
		'post_id' => $id,
		'nonce'   => '' !== $nonce ? $nonce : wp_create_nonce( 'dropoff_files_flake_' . $id ),
		'crop'    => wp_json_encode( array( 'cx' => 0.4, 'cy' => 0.5, 'zoom' => 1.5 ) ),
	);
	foreach ( $files as $key => $path ) {
		$post[ $key ] = new CURLFile( $path, '', basename( $path ) );
	}
	[ $status, , $body ] = req( $ajax, $cookies, $post );
	return array( $status, json_decode( $body, true )['data'] ?? array() );
}

/** Saves the drop-off's form with a decoration mode, as its Update button does. */
function set_mode( int $id, string $mode ): void {
	$_POST = array(
		Dropoff_Files_Post_Type::NONCE => wp_create_nonce( 'dropoff_files_save_' . $id ),
		'dropoff_files'                => array( 'intro' => '', 'status' => 'open', 'password' => Dropoff_Files_Post_Type::saved_password( $id ), 'decoration' => $mode ),
	);
	wp_update_post( array( 'ID' => $id ) );
	$_POST = array();
}

function deco( string $url, array $cookies = array() ): array {
	[ , , $body ] = req( $url, $cookies );
	preg_match( '#<script type="application/json" id="dof-data">(.*?)</script>#s', $body, $m );
	return json_decode( $m[1] ?? '', true )['decoration'] ?? array();
}

$d   = make_dropoff( 'Decoration test', 'publish', array() );
$url = Dropoff_Files_Post_Type::page_url( $d );

echo "Default\n";
check( array( 'mode' => 'confetti', 'image' => '' ) === deco( $url ), 'a drop-off without a choice shows confetti' );

echo "Upload and reframe\n";
[ $status, $data ] = flake_upload( $d, $admin, array( 'flake' => "$samples/flake.png", 'original' => "$samples/s.jpg" ) );
check( 200 === $status && ! empty( $data['ver'] ), 'round image and original saved' );
wp_cache_flush(); // Saved by the web server's process.
$meta = get_post_meta( $d, Dropoff_Files_Decoration::IMAGE_META, true );
check( 'jpg' === $meta['ext'] && 0.4 === $meta['crop']['cx'] && 1.5 === $meta['crop']['zoom'], 'framing and type of the original kept' );
[ $status, , $body ] = req( add_query_arg( array( 'action' => 'dropoff_files_flake_file', 'post_id' => $d, 'kind' => 'original', 'nonce' => wp_create_nonce( 'dropoff_files_flake_' . $d ) ), $ajax ), $admin );
check( 200 === $status && hash_file( 'sha256', "$samples/s.jpg" ) === hash( 'sha256', $body ), 'Reframe gets the original back, identical' );
$ver = (int) $data['ver'];
sleep( 1 );
[ $status, $data ] = flake_upload( $d, $admin, array( 'flake' => "$samples/flake.png" ) );
check( 200 === $status && (int) $data['ver'] > $ver, 'reframing without a new picture: new round image, same original (new address, so browsers reload it)' );

echo "Refused\n";
$evil = sys_get_temp_dir() . '/dropoff-evil.png';
file_put_contents( $evil, '<?php echo 1;' );
[ $status ] = flake_upload( $d, $admin, array( 'flake' => "$samples/flake300.png" ) );
check( 415 === $status, 'round image not 256 x 256: refused' );
[ $status ] = flake_upload( $d, $admin, array( 'flake' => $evil ) );
check( 415 === $status, 'PHP named .png as the round image: refused' );
[ $status ] = flake_upload( $d, $admin, array( 'flake' => "$samples/flake.png", 'original' => $evil ) );
check( 415 === $status, 'PHP named .png as the original: refused' );
unlink( $evil );
[ $status ] = flake_upload( $d, $admin, array( 'flake' => "$samples/flake.png" ), 'bad' );
check( 403 === $status, 'wrong nonce: refused' );
[ $status ] = flake_upload( $d, array(), array( 'flake' => "$samples/flake.png" ) );
check( 200 !== $status, "logged out: refused ($status)" );

echo "Modes on the page\n";
set_mode( $d, 'image' );
$deco = deco( $url );
check( 'image' === ( $deco['mode'] ?? '' ) && str_contains( $deco['image'] ?? '', '?flake=' ), 'Round image: the page gets the image address' );
[ $status, $headers, $body ] = req( $deco['image'] );
check( 200 === $status && 'image/png' === ( $headers['content-type'][0] ?? '' ) && hash_file( 'sha256', "$samples/flake.png" ) === hash( 'sha256', $body ), 'the page serves the round image' );
set_mode( $d, 'both' );
check( 'both' === ( deco( $url )['mode'] ?? '' ), 'Both' );
set_mode( $d, 'none' );
check( 'none' === ( deco( $url )['mode'] ?? '' ), 'Nothing' );
[ $status ] = req( $deco['image'] );
check( 404 === $status, 'image not served when the drop-off does not use it' );
set_mode( $d, 'image' );

echo "Regenerate, remove, password, delete\n";
$token_before = Dropoff_Files_Post_Type::get( $d, 'token' );
Dropoff_Files_Post_Type::regenerate_token( $d );
$url  = Dropoff_Files_Post_Type::page_url( $d );
$deco = deco( $url );
[ $status ] = req( $deco['image'] ?? '' );
check( 200 === $status && str_contains( $deco['image'], Dropoff_Files_Post_Type::get( $d, 'token' ) ), 'follows a regenerated link' );
[ $status ] = req( $ajax, $admin, array( 'action' => 'dropoff_files_flake_delete', 'post_id' => $d, 'nonce' => wp_create_nonce( 'dropoff_files_flake_' . $d ) ) );
check( 200 === $status && array( 'mode' => 'confetti', 'image' => '' ) === deco( $url ), 'Remove: Round image without an image falls back to confetti' );
flake_upload( $d, $admin, array( 'flake' => "$samples/flake.png", 'original' => "$samples/s.jpg" ) );
$locked = make_dropoff( 'Decoration locked', 'publish', array( 'password' => 'pw', 'decoration' => 'image' ) );
flake_upload( $locked, $admin, array( 'flake' => "$samples/flake.png", 'original' => "$samples/s.jpg" ) );
set_mode( $locked, 'image' );
[ $status, $headers, $body ] = req( add_query_arg( 'flake', 1, Dropoff_Files_Post_Type::page_url( $locked ) ) );
check( str_contains( $body, 'dropoff_files_password' ) && 'image/png' !== ( $headers['content-type'][0] ?? '' ), 'protected drop-off: no image without the password' );
$dir = Dropoff_Files_Storage::dropoff_dir( Dropoff_Files_Post_Type::get( $d, 'token' ) ) . '/_decoration';
check( is_file( $dir . '/flake.png' ), 'stored in the drop-off folder' );
wp_delete_post( $d, true );
check( ! file_exists( $dir ), 'deleted with the drop-off' );

finish();
