<?php
/**
 * Phase 2 public page check: real HTTP requests to a local WordPress where the plugin is active.
 *
 *   php tests/check-public.php "/path/to/site/app/public"
 *
 * Creates test drop-offs, requests their pages, then deletes them. Never run it on production.
 */

require __DIR__ . '/bootstrap.php';

function add_uploader( int $dropoff_id, string $name ): string {
	global $wpdb;
	$key = Dropoff_Files_Storage::generate_token();
	$now = current_time( 'mysql', true );
	$wpdb->insert( Dropoff_Files_Activator::uploaders_table(), array( 'dropoff_id' => $dropoff_id, 'key_hash' => hash( 'sha256', $key ), 'name' => $name, 'comment' => '', 'created_at' => $now, 'updated_at' => $now ) );
	return $key;
}

function uploader_name( string $key ): string {
	global $wpdb;
	return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM ' . Dropoff_Files_Activator::uploaders_table() . ' WHERE key_hash = %s', hash( 'sha256', $key ) ) ); // phpcs:ignore
}


$open     = make_dropoff( 'Open & test', 'publish', array( 'intro' => "First line\nSecond <i>line</i>" ) );
$locked   = make_dropoff( 'Locked test', 'publish', array( 'password' => 'pw-right' ) );
$guarded  = make_dropoff( 'Rate test', 'publish', array( 'password' => 'pw-right' ) );
$closed   = make_dropoff( 'Closed test', 'publish', array( 'status' => 'closed' ) );
$draft    = make_dropoff( 'Draft test', 'draft', array() );
$url      = static fn( int $id ): string => Dropoff_Files_Post_Type::page_url( $id );
$u_cookie = Dropoff_Files_Uploaders::key_cookie( $open );
$n_cookie = Dropoff_Files_Uploaders::name_cookie( $open );

echo "Not found\n";
foreach ( array( 'wrong token' => home_url( '/dropoff/not-a-token/' ), 'unknown valid token' => home_url( '/dropoff/' . Dropoff_Files_Storage::generate_token() . '/' ), 'closed' => $url( $closed ), 'draft' => $url( $draft ) ) as $what => $u ) {
	[ $status, $headers, $body ] = req( $u );
	check( 404 === $status && str_contains( $body, 'does not exist or is no longer available' ), "404 for $what" );
}
check( str_contains( implode( ' ', $headers['x-robots-tag'] ?? array() ), 'noindex' ), '404 has X-Robots-Tag noindex' );

echo "Open page\n";
[ $status, $headers, $body ] = req( $url( $open ) );
check( 200 === $status, '200 for an open drop-off' );
check( 'noindex, nofollow' === ( $headers['x-robots-tag'][0] ?? '' ), 'X-Robots-Tag: noindex, nofollow' );
check( 'no-referrer' === ( $headers['referrer-policy'][0] ?? '' ), 'Referrer-Policy: no-referrer' );
check( str_contains( implode( ',', $headers['cache-control'] ?? array() ), 'no-store' ), 'Cache-Control: no-store' );
check( str_contains( $headers['content-security-policy'][0] ?? '', "default-src 'none'" ), 'CSP: nothing from elsewhere' );
check( 'DENY' === ( $headers['x-frame-options'][0] ?? '' ), 'X-Frame-Options: DENY' );
check( str_contains( $body, '<meta name="robots" content="noindex, nofollow">' ), 'meta robots noindex' );
check( str_contains( $body, '<h1>Open &amp; test</h1>' ), 'title escaped once' );
check( str_contains( $body, "First line<br />\nSecond line" ), 'intro: plain text, line breaks kept' );
check( str_contains( $body, 'name="dropoff_files_name"' ) && str_contains( $body, 'id="dof-personal" hidden' ), 'asks for the name, no personal link yet' );
preg_match_all( '/(?:src|href|action)="(https?:)?\/\/([^\/"]+)/', $body, $m );
$hosts = array_unique( $m[2] );
check( array( wp_parse_url( home_url(), PHP_URL_HOST ) ) === array_values( $hosts ), 'no third-party address (only ' . implode( ', ', $hosts ) . ')' );

echo "Name\n";
[ $status, , $body ] = req( $url( $open ), array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => '  ' ) );
check( 400 === $status && str_contains( $body, 'Please enter your name.' ), 'empty name refused' );
[ $status, $headers ] = req( $url( $open ), array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Marie <b>' ) );
$cookies = set_cookies( $headers );
check( 303 === $status && 'Marie' === ( $cookies[ $n_cookie ] ?? '' ), 'name saved in its cookie, tags stripped' );
check( (bool) preg_grep( '/^' . $n_cookie . '=.*path=\/dropoff\/;.*httponly;.*samesite=lax/i', $headers['set-cookie'] ?? array() ), 'cookie limited to /dropoff/, HttpOnly, SameSite=Lax' );
[ , , $body ] = req( $url( $open ), $cookies );
check( str_contains( $body, 'Uploading as <strong>Marie</strong>' ) && str_contains( $body, '?change=name' ), '"Uploading as Marie · change"' );
[ , , $body ] = req( $url( $open ) . '?change=name', $cookies );
check( str_contains( $body, 'value="Marie"' ), 'change shows the form with the name' );

echo "Personal link\n";
$key = add_uploader( $open, 'Paul' );
[ $status, $headers ] = req( $url( $open ) . '?u=' . $key );
$cookies = set_cookies( $headers );
check( 303 === $status && $url( $open ) === ( $headers['location'][0] ?? '' ), 'redirects to the plain URL' );
check( $key === ( $cookies[ $u_cookie ] ?? '' ) && 'Paul' === ( $cookies[ $n_cookie ] ?? '' ), 'sets the uploader and name cookies' );
[ , , $body ] = req( $url( $open ), $cookies );
check( str_contains( $body, 'Uploading as <strong>Paul</strong>' ) && str_contains( $body, esc_attr( $url( $open ) . '?u=' . $key ) ), 'shows the uploader and the personal link' );
[ $status ] = req( $url( $open ), $cookies, array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Paul B' ) );
check( 303 === $status && 'Paul B' === uploader_name( $key ), 'changing the name renames the uploader' );
[ $status, $headers ] = req( $url( $open ) . '?u=' . Dropoff_Files_Storage::generate_token() );
check( 303 === $status && ! isset( set_cookies( $headers )[ $u_cookie ] ), 'wrong key ignored' );
[ , $headers ] = req( $url( $open ) . '?u=' . add_uploader( $locked, 'Other' ) );
check( ! isset( set_cookies( $headers )[ $u_cookie ] ), "another drop-off's key ignored" );

echo "Password\n";
$lkey = add_uploader( $locked, 'Lou' );
[ $status, $headers ] = req( $url( $locked ) . '?u=' . $lkey );
$lcookies = set_cookies( $headers );
[ $status, , $body ] = req( $url( $locked ), $lcookies );
check( 200 === $status && str_contains( $body, 'name="dropoff_files_password"' ) && ! str_contains( $body, 'Lou' ), 'personal link still asks for the password' );
[ $status, , $body ] = req( $url( $locked ), array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Sneaky' ) );
check( str_contains( $body, 'name="dropoff_files_password"' ), 'name form unreachable without the password' );
[ $status, , $body ] = req( $url( $locked ), array(), array( 'dropoff_files_password' => 'nope' ) );
check( 403 === $status && str_contains( $body, 'Wrong password.' ), 'wrong password: 403' );
[ $status, $headers ] = req( $url( $locked ), array(), array( 'dropoff_files_password' => 'pw-right' ) );
$pcookies = set_cookies( $headers );
check( 303 === $status && isset( $pcookies[ Dropoff_Files_Router::password_cookie( $locked ) ] ), 'right password: cookie and redirect' );
[ $status, , $body ] = req( $url( $locked ), $pcookies + $lcookies );
check( 200 === $status && str_contains( $body, 'Uploading as <strong>Lou</strong>' ), 'page opens with the cookie' );
$_POST = array( Dropoff_Files_Post_Type::NONCE => wp_create_nonce( 'dropoff_files_save_' . $locked ), 'dropoff_files' => array( 'status' => 'open', 'password' => 'pw-new' ) );
wp_update_post( array( 'ID' => $locked ) );
$_POST = array();
[ , , $body ] = req( $url( $locked ), $pcookies + $lcookies );
check( str_contains( $body, 'name="dropoff_files_password"' ), 'changing the password asks for it again' );

echo "Attempt limits\n";
for ( $i = 1; $i <= 5; $i++ ) {
	req( $url( $guarded ), array(), array( 'dropoff_files_password' => 'nope' . $i ) );
}
[ $status, $headers, $body ] = req( $url( $guarded ), array(), array( 'dropoff_files_password' => 'pw-right' ) );
check( 403 === $status && str_contains( $body, 'Too many attempts' ) && ! set_cookies( $headers ), '6th attempt refused, even with the right password' );
clear_counters();

echo "Regenerate\n";
$old_url = $url( $open );
Dropoff_Files_Post_Type::regenerate_token( $open );
[ $status ] = req( $old_url, $cookies );
check( 404 === $status, 'old URL: 404' );
[ $status, , $body ] = req( $url( $open ), $cookies );
check( 200 === $status && str_contains( $body, 'Uploading as <strong>Paul B</strong>' ) && str_contains( $body, esc_attr( $url( $open ) . '?u=' . $key ) ), 'cookies still work on the new URL, personal link updated' );
[ , $headers ] = req( $old_url . '?u=' . $key );
check( ! set_cookies( $headers ), 'old personal link dead' );

echo "Uploader creation (used by phase 3)\n";
$_COOKIE = array();
check( null === Dropoff_Files_Uploaders::current_or_create( $draft ), 'no name: no uploader' );
$_COOKIE = array( Dropoff_Files_Uploaders::name_cookie( $closed ) => 'Zoé' );
$row     = Dropoff_Files_Uploaders::current_or_create( $closed );
check( $row && 'Zoé' === $row->name && Dropoff_Files_Storage::is_valid_token( $row->key ) && $row->key === ( $_COOKIE[ Dropoff_Files_Uploaders::key_cookie( $closed ) ] ?? '' ), 'created with the name, key in the cookie' );
check( $row && (int) $row->id === (int) Dropoff_Files_Uploaders::current_or_create( $closed )->id, 'second call returns the same uploader' );

echo "Deactivate / reactivate\n";
deactivate_plugins( PLUGIN );
[ $status, , $body ] = req( $url( $open ), $cookies );
check( ! str_contains( $body, 'Paul B' ), 'inactive: the URL no longer serves the page' );
activate_plugin( PLUGIN );
[ $status ] = req( $url( $open ), $cookies );
check( 200 === $status, 'reactivated: page back' );

finish();
