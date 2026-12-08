<?php
/**
 * Phase 4 check: ZIP archives and the owner's admin actions, on a local WordPress.
 *
 *   php tests/check-zip.php "/path/to/site/app/public" /path/to/samples [--big]
 *
 * Samples as for check-upload.php. --big also builds a ZIP over 5 GB from sparse files
 * (needs about 12 GB of free disk for a moment). Uses unzip, python3 and ditto (macOS).
 * Creates test drop-offs, then deletes them. Never run it on production.
 */

require __DIR__ . '/bootstrap.php';

$samples = rtrim( $argv[2] ?? '', '/' );
$big     = in_array( '--big', $argv, true );
$scratch = sys_get_temp_dir() . '/dropoff-zip-check';
exec( 'rm -rf ' . escapeshellarg( $scratch ) );
mkdir( $scratch );

/** An uploader row. */
function uploader( int $dropoff_id, string $name, string $comment = '' ): object {
	global $wpdb;
	$now = current_time( 'mysql', true );
	$wpdb->insert( Dropoff_Files_Activator::uploaders_table(), array( 'dropoff_id' => $dropoff_id, 'key_hash' => hash( 'sha256', wp_generate_password( 30, false ) ), 'name' => $name, 'comment' => $comment, 'created_at' => $now, 'updated_at' => $now ) );
	return $wpdb->get_row( 'SELECT * FROM ' . Dropoff_Files_Activator::uploaders_table() . ' WHERE id = ' . (int) $wpdb->insert_id ); // phpcs:ignore
}

/** A finished upload: the file copied (or made sparse) into the uploader's folder, and its row. */
function add_file( int $dropoff_id, object $u, string $source, string $name, string $comment = '', bool $crc = true, int $sparse = 0 ): object {
	global $wpdb;
	$dir = Dropoff_Files_Files::uploader_dir( $dropoff_id, (int) $u->id );
	wp_mkdir_p( $dir );
	if ( $sparse ) {
		$h = fopen( "$dir/$name", 'w' );
		ftruncate( $h, $sparse );
		fclose( $h );
	} else {
		copy( $source, "$dir/$name" );
	}
	$now = current_time( 'mysql', true );
	$wpdb->insert(
		Dropoff_Files_Files::table(),
		array(
			'dropoff_id'    => $dropoff_id,
			'uploader_id'   => (int) $u->id,
			'original_name' => $name,
			'stored_name'   => $name,
			'kind'          => 'image',
			'mime'          => (string) ( new finfo( FILEINFO_MIME_TYPE ) )->file( "$dir/$name" ),
			'size'          => filesize( "$dir/$name" ),
			'crc32'         => $crc ? hash_file( 'crc32b', "$dir/$name" ) : '',
			'comment'       => $comment,
			'status'        => 'ready',
			'created_at'    => $now,
			'updated_at'    => $now,
		)
	);
	return Dropoff_Files_Files::get( (int) $wpdb->insert_id );
}

/** Builds until ready; returns [steps, longest step in seconds]. */
function build( int $id, string $scope, float $budget = Dropoff_Files_Zip::BUDGET, int $piece = Dropoff_Files_Zip::PIECE, ?callable $between = null ): array {
	$steps   = 0;
	$longest = 0.0;
	do {
		$t       = microtime( true );
		$s       = Dropoff_Files_Zip::step( $id, $scope, $budget, $piece );
		$longest = max( $longest, microtime( true ) - $t );
		++$steps;
		if ( $between ) {
			$between( $steps );
		}
	} while ( 'ready' !== $s['status'] && $steps < 10000 );
	return array( $steps, $longest );
}

function zip_path( int $id, string $scope ): string {
	$s = Dropoff_Files_Zip::state( $id, $scope );
	return Dropoff_Files_Zip::root_dir() . '/' . $s['dir'] . '/' . $s['name'];
}

/** unzip -t, Python's zipfile (CRC of every entry) and macOS's ditto. Returns [ok, names, extracted dir]. */
function verify_zip( string $zip, string $into ): array {
	exec( 'unzip -tqq ' . escapeshellarg( $zip ) . ' 2>&1', $out, $unzip );
	$py = 'import sys, zipfile; z = zipfile.ZipFile(sys.argv[1]); bad = z.testzip(); print("BAD " + bad if bad else "OK"); [print(n) for n in z.namelist()]';
	exec( 'python3 -c ' . escapeshellarg( $py ) . ' ' . escapeshellarg( $zip ) . ' 2>&1', $lines, $python );
	exec( 'ditto -x -k ' . escapeshellarg( $zip ) . ' ' . escapeshellarg( $into ) . ' 2>&1', $dout, $ditto );
	return array( 0 === $unzip && 0 === $python && 'OK' === ( $lines[0] ?? '' ) && 0 === $ditto, array_slice( $lines, 1 ), $into, implode( ' ', array_merge( $out, $dout ) ) );
}

$d      = make_dropoff( 'Zip test: Café & Co', 'publish', array() );
$marie  = uploader( $d, 'Marie', "Shot on day 2.\nAll in 4K." );
$paul   = uploader( $d, 'Paul' );
$marie2 = uploader( $d, 'marie', 'The other Marie' );
$odd    = uploader( $d, 'A/B: "C"' );
$files  = array(
	add_file( $d, $marie, "$samples/s.jpg", 'IMG_1.jpg', "Best take\nkeep it" ),
	add_file( $d, $marie, "$samples/s.heic", 'IMG_2.HEIC' ),
	add_file( $d, $marie, "$samples/s.mov", 'clip.mov', 'B-roll' ),
	add_file( $d, $paul, "$samples/s.jpg", 'IMG_1.jpg' ),
	add_file( $d, $paul, "$samples/s.tiff", 'scan é.tiff', '', false ), // No CRC: computed while building.
	add_file( $d, $marie2, "$samples/s.png", 'Shot.png' ),
	add_file( $d, $odd, "$samples/s.mp4", 'clip.mp4' ),
);

echo "Content\n";
$names = Dropoff_Files_Zip::entry_names( Dropoff_Files_Zip::rows( $d, 'all' ), 'all' );
$expected_names = array( 'comments.txt', 'A-B- -C-/clip.mp4', 'Marie/clip.mov', 'Marie/IMG_1.jpg', 'Marie/IMG_2.HEIC', 'marie (2)/Shot.png', 'Paul/IMG_1.jpg', 'Paul/scan é.tiff' );
$text = Dropoff_Files_Zip::comments_txt( Dropoff_Files_Zip::rows( $d, 'all' ), 'Zip test: Café & Co' );
check( str_starts_with( $text, "\xEF\xBB\xBFZip test: Café & Co\r\n" ) && str_contains( $text, "Marie: Shot on day 2. / All in 4K.\r\n" ) && str_contains( $text, "Paul: —\r\n" ), 'comments.txt: general comments, line breaks flattened, BOM, CRLF' );
check( str_contains( $text, "IMG_1.jpg – Marie – Best take / keep it\r\n" ) && str_contains( $text, "IMG_1.jpg – Paul\r\n" ) && str_contains( $text, "clip.mov – Marie – B-roll\r\n" ), 'comments.txt: one line per file "filename – name – comment"' );

echo "Whole drop-off ZIP, in small steps\n";
$cut = false;
[ $steps, $longest ] = build(
	$d,
	'all',
	0.0001,
	4 * MB_IN_BYTES,
	static function () use ( $d, &$cut ) {
		$s = Dropoff_Files_Zip::state( $d, 'all' );
		// Once, in the middle of the MOV: bytes written after the last save, as by a request killed mid-piece.
		if ( ! $cut && ! empty( $s['pending'] ) && 'Marie/clip.mov' === $s['pending']['name'] && $s['pending']['copied'] > 0 ) {
			file_put_contents( Dropoff_Files_Zip::root_dir() . '/' . $s['dir'] . '/' . Dropoff_Files_Zip::PART_NAME, str_repeat( 'GARBAGE', 1000 ), FILE_APPEND );
			$cut = true;
		}
	}
);
check( $cut && $steps > 15, "built in $steps steps, one cut mid-file then recovered" );
$zip = zip_path( $d, 'all' );
[ $ok, $listed, $dir, $err ] = verify_zip( $zip, "$scratch/all" );
check( $ok, 'valid for unzip -t, Python zipfile (every CRC) and ditto' . ( $ok ? '' : ": $err" ) );
check( $expected_names === $listed, 'one folder per uploader name, same names twice → "marie (2)", odd characters replaced: ' . implode( ', ', $listed ) );
$same = true;
foreach ( $files as $f ) {
	$same = $same && hash_file( 'sha256', Dropoff_Files_Files::abs_path( $f ) ) === @hash_file( 'sha256', "$dir/" . $names[ (int) $f->id ] );
}
check( $same, 'every extracted file identical to the original' );
check( $text === file_get_contents( "$dir/comments.txt" ), 'comments.txt inside the ZIP' );
check( 8 === strlen( Dropoff_Files_Files::get( (int) $files[4]->id )->crc32 ), 'missing CRC computed and stored while building' );
check( 'Zip-test-Cafe-Co_' . wp_date( 'Y-m-d' ) . '.zip' === basename( $zip ), 'archive name: ' . basename( $zip ) );

echo "Uploader ZIP\n";
build( $d, 'u' . $paul->id );
[ $ok, $listed, $dir ] = verify_zip( zip_path( $d, 'u' . $paul->id ), "$scratch/paul" );
check( $ok && array( 'comments.txt', 'IMG_1.jpg', 'scan é.tiff' ) === $listed, 'Paul\'s files at the root: ' . implode( ', ', $listed ) );
$ptext = (string) file_get_contents( "$dir/comments.txt" );
check( str_contains( $ptext, 'Paul: —' ) && ! str_contains( $ptext, 'Marie' ), "comments.txt has Paul only" );
check( str_contains( basename( zip_path( $d, 'u' . $paul->id ) ), '_Paul_' ), 'name: ' . basename( zip_path( $d, 'u' . $paul->id ) ) );

echo "Served by Apache\n";
$summary = Dropoff_Files_Zip::summary( $d, 'all' );
[ $status, $headers, $body ] = req( $summary['url'] );
check( 200 === $status && hash( 'sha256', $body ) === hash_file( 'sha256', $zip ), 'download URL serves the archive' );
check( str_contains( implode( ' ', $headers['content-disposition'] ?? array() ), 'attachment' ) && str_contains( implode( ' ', $headers['x-robots-tag'] ?? array() ), 'noindex' ), 'download forced, noindex' );
[ $status ] = req( dirname( $summary['url'] ) . '/' );
check( 403 === $status, "archive folder not listed: $status" );
[ $status, , $body ] = req( dirname( dirname( $summary['url'] ) ) . '/' );
check( ( 403 === $status || 200 === $status ) && '' === $body, "ZIP root folder not listed ($status, empty index)" );
check( preg_match( '#/dropoff-files/[A-Za-z0-9_-]{22}/[A-Za-z0-9_-]{22}/#', $summary['url'] ), 'URL holds two random parts' );

echo "Invalidation\n";
$wpdb->update( Dropoff_Files_Files::table(), array( 'comment' => 'changed behind its back' ), array( 'id' => (int) $files[3]->id ) );
check( ! Dropoff_Files_Zip::is_ready( $d, 'all' ), 'fingerprint: a changed comment makes it stale even without the hook' );
$wpdb->update( Dropoff_Files_Files::table(), array( 'comment' => '' ), array( 'id' => (int) $files[3]->id ) );
$paul_zip = zip_path( $d, 'u' . $paul->id );
Dropoff_Files_Upload::changed( $d, (int) $paul->id );
check( ! file_exists( $zip ) && ! file_exists( $paul_zip ) && 'none' === Dropoff_Files_Zip::state( $d, 'all' )['status'], "a change of Paul's deletes the drop-off ZIP and Paul's ZIP" );
build( $d, 'u' . $marie->id );
Dropoff_Files_Upload::changed( $d, (int) $paul->id );
check( Dropoff_Files_Zip::is_ready( $d, 'u' . $marie->id ), "Marie's ZIP untouched by Paul's change" );

echo "Admin over HTTP\n";
$admin = admin_cookies();
$file = $files[2]; // The MOV.
$dl   = admin_url( 'admin-post.php?action=dropoff_files_download&file=' . $file->id );
[ $status, $headers, $body ] = req( $dl . '&_wpnonce=' . wp_create_nonce( 'dropoff_files_download_' . $file->id ), $admin );
check( 200 === $status && hash( 'sha256', $body ) === hash_file( 'sha256', Dropoff_Files_Files::abs_path( $file ) ) && str_contains( $headers['content-disposition'][0] ?? '', 'attachment' ), 'single download: identical, as attachment' );
$ch = curl_init( $dl . '&_wpnonce=' . wp_create_nonce( 'dropoff_files_download_' . $file->id ) );
curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_COOKIE => http_build_query( $admin, '', '; ', PHP_QUERY_RFC3986 ), CURLOPT_RANGE => '1000-1999' ) );
$part = (string) curl_exec( $ch );
check( 206 === curl_getinfo( $ch, CURLINFO_RESPONSE_CODE ) && substr( (string) file_get_contents( Dropoff_Files_Files::abs_path( $file ) ), 1000, 1000 ) === $part, 'Range request: 206 with the right bytes (resumable)' );
[ $status ] = req( $dl . '&_wpnonce=bad', $admin );
check( 403 === $status, "wrong nonce refused: $status" );
[ $status, , $body ] = req( $dl . '&_wpnonce=' . wp_create_nonce( 'dropoff_files_download_' . $file->id ) );
check( 200 !== $status || ! str_contains( $body, 'ftyp' ), "logged out: no file ($status)" );

$jpg = $files[0];
[ $status, $headers, $body ] = req( admin_url( 'admin-post.php?action=dropoff_files_preview&file=' . $jpg->id . '&_wpnonce=' . wp_create_nonce( 'dropoff_files_preview_' . $jpg->id ) ), $admin );
check( 200 === $status && 'image/jpeg' === ( $headers['content-type'][0] ?? '' ) && hash_file( 'sha256', Dropoff_Files_Files::abs_path( $jpg ) ) === hash( 'sha256', $body ), 'gallery preview: the JPEG shown as is' );
$heic = $files[1];
[ $status ] = req( admin_url( 'admin-post.php?action=dropoff_files_preview&file=' . $heic->id . '&_wpnonce=' . wp_create_nonce( 'dropoff_files_preview_' . $heic->id ) ), $admin );
check( 404 === $status, 'no preview for HEIC (type shown instead)' );
[ $status ] = req( admin_url( 'admin-post.php?action=dropoff_files_preview&file=' . $jpg->id . '&_wpnonce=bad' ), $admin );
check( 403 === $status, 'preview refused without its nonce' );

$ajax = admin_url( 'admin-ajax.php' );
$n    = 0;
do {
	[ $status, , $body ] = req( $ajax, $admin, array( 'action' => 'dropoff_files_zip_step', 'post_id' => $d, 'scope' => 'u' . $paul->id, 'nonce' => wp_create_nonce( 'dropoff_files_zip_' . $d ) ) );
	$json = json_decode( $body, true );
} while ( 'ready' !== ( $json['data']['status'] ?? '' ) && ++$n < 20 );
check( 'ready' === ( $json['data']['status'] ?? '' ) && str_ends_with( $json['data']['url'], '.zip' ), 'Build ZIP through admin-ajax' );
[ $status ] = req( $ajax, $admin, array( 'action' => 'dropoff_files_zip_step', 'post_id' => $d, 'scope' => '../x', 'nonce' => wp_create_nonce( 'dropoff_files_zip_' . $d ) ) );
check( 404 === $status, 'invalid archive scope refused' );
[ $status ] = req( $ajax, array(), array( 'action' => 'dropoff_files_zip_step', 'post_id' => $d, 'scope' => 'all', 'nonce' => 'x' ) );
check( 200 !== $status, "logged out: no ZIP step ($status)" );

wp_cache_flush(); // The ZIP was built by another process (admin-ajax): read its state afresh.
$paul_zip = zip_path( $d, 'u' . $paul->id );
check( is_file( $paul_zip ), 'Paul\'s ZIP exists before' );
$victim   = $files[3];
[ $status ] = req( admin_url( 'admin-post.php?action=dropoff_files_delete_file&file=' . $victim->id . '&_wpnonce=' . wp_create_nonce( 'dropoff_files_delete_file_' . $victim->id ) ), $admin );
check( 302 === $status && null === Dropoff_Files_Files::get( (int) $victim->id ) && ! is_file( Dropoff_Files_Files::abs_path( $victim ) ) && ! file_exists( $paul_zip ), "delete a file: row, bytes and Paul's ZIP gone ($status, row " . ( Dropoff_Files_Files::get( (int) $victim->id ) ? 'kept' : 'gone' ) . ', zip ' . ( file_exists( $paul_zip ) ? 'kept' : 'gone' ) . ')' );
wp_cache_flush();
$marie_zip = zip_path( $d, 'u' . $marie->id );
$marie_dir = Dropoff_Files_Files::uploader_dir( $d, (int) $marie->id );
[ $status ] = req( admin_url( 'admin-post.php?action=dropoff_files_delete_uploader&uploader=' . $marie->id . '&_wpnonce=' . wp_create_nonce( 'dropoff_files_delete_uploader_' . $marie->id ) ), $admin );
check( 302 === $status && ! is_dir( $marie_dir ) && ! file_exists( $marie_zip ) && ! Dropoff_Files_Zip::rows( $d, 'u' . $marie->id ) && null === $wpdb->get_row( 'SELECT id FROM ' . Dropoff_Files_Activator::uploaders_table() . ' WHERE id = ' . (int) $marie->id ), 'delete an uploader: rows, folder and ZIP gone' ); // phpcs:ignore
[ $status, , $body ] = req( admin_url( 'post.php?post=' . $d . '&action=edit' ), $admin );
check( 200 === $status && str_contains( $body, 'id="dropoff-files-files"' ) && str_contains( $body, 'scan é.tiff' ) && ! str_contains( $body, 'IMG_2.HEIC' ), 'Files box lists what is left' );

echo "Deleting the drop-off removes its ZIPs\n";
build( $d, 'all' );
$all = zip_path( $d, 'all' );
wp_delete_post( $d, true );
check( ! file_exists( $all ) && ! file_exists( dirname( $all ) ), 'ZIP and its folder gone' );

if ( $big ) {
	echo "ZIP over 5 GB\n";
	$b  = make_dropoff( 'Big zip test', 'publish', array() );
	$bu = uploader( $b, 'Big' );
	foreach ( array( 1, 2, 3 ) as $i ) {
		add_file( $b, $bu, '', "rush-$i.mov", '', true, (int) ( 1.9 * GB_IN_BYTES ) );
	}
	add_file( $b, $bu, "$samples/s.jpg", 'last.jpg' );
	$t = microtime( true );
	[ $steps, $longest ] = build( $b, 'all' );
	$bzip = zip_path( $b, 'all' );
	check( filesize( $bzip ) > 5 * GB_IN_BYTES && $longest < 120, sprintf( '%s built in %d steps, longest step %.1f s (limit 120 s), total %.0f s', size_format( filesize( $bzip ), 1 ), $steps, $longest, microtime( true ) - $t ) );
	[ $ok, $listed, , $err ] = verify_zip( $bzip, "$scratch/big" );
	check( $ok && array( 'comments.txt', 'Big/last.jpg', 'Big/rush-1.mov', 'Big/rush-2.mov', 'Big/rush-3.mov' ) === $listed, 'ZIP64 archive valid for unzip, Python and ditto' . ( $ok ? '' : ": $err" ) );
	check( hash_file( 'sha256', "$samples/s.jpg" ) === hash_file( 'sha256', "$scratch/big/Big/last.jpg" ), 'file after the 4 GB mark extracted identical' );
}

exec( 'rm -rf ' . escapeshellarg( $scratch ) );
finish();
