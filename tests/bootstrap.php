<?php
/**
 * Shared setup of the HTTP checks: loads WordPress from $argv[1], request and cookie helpers.
 * Every drop-off made with make_dropoff() is deleted by finish().
 */

$root = rtrim( $argv[1] ?? '', '/' );
if ( ! is_file( $root . '/wp-load.php' ) ) {
	fwrite( STDERR, "Usage: php tests/<check>.php /path/to/wordpress\n" );
	exit( 2 );
}
$_SERVER['HTTP_HOST'] = $_SERVER['HTTP_HOST'] ?? 'localhost';
require $root . '/wp-load.php';
ini_set( 'display_errors', 'stderr' ); // WordPress turns them off; a check must never die silently.
require_once ABSPATH . 'wp-admin/includes/plugin.php';

const PLUGIN = 'dropoff-files/dropoff-files.php';
$fails   = 0;
$created = array();
function check( bool $ok, string $what ): void {
	global $fails;
	echo ( $ok ? '  ok   ' : '  FAIL ' ) . $what . "\n";
	$fails += $ok ? 0 : 1;
}

/**
 * One request, no redirect followed. Returns [status, headers (lowercase name => list), body].
 */
function req( string $url, array $cookies = array(), ?array $post = null ): array {
	$ch = curl_init( $url );
	$headers = array();
	curl_setopt_array(
		$ch,
		array(
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_SSL_VERIFYPEER => false, // Local's self-signed certificate.
			CURLOPT_SSL_VERIFYHOST => 0,
			CURLOPT_COOKIE         => http_build_query( $cookies, '', '; ', PHP_QUERY_RFC3986 ),
			CURLOPT_HEADERFUNCTION => static function ( $ch, $line ) use ( &$headers ) {
				$parts = explode( ':', $line, 2 );
				if ( 2 === count( $parts ) ) {
					$headers[ strtolower( trim( $parts[0] ) ) ][] = trim( $parts[1] );
				}
				return strlen( $line );
			},
		)
	);
	if ( null !== $post ) {
		curl_setopt( $ch, CURLOPT_POSTFIELDS, $post ); // Multipart: values may be CURLStringFile.
	}
	$body   = (string) curl_exec( $ch );
	$status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
	return array( $status, $headers, $body );
}

/** Cookies set by a response: name => value (deleted cookies left out). */
function set_cookies( array $headers ): array {
	$out = array();
	foreach ( $headers['set-cookie'] ?? array() as $line ) {
		[ $pair ] = explode( ';', $line, 2 );
		[ $name, $value ] = array_map( 'urldecode', explode( '=', $pair, 2 ) );
		if ( 'deleted' !== $value && '' !== $value ) {
			$out[ $name ] = $value;
		}
	}
	return $out;
}

function make_dropoff( string $title, string $status, array $fields ): int {
	global $created;
	$id = wp_insert_post( array( 'post_type' => Dropoff_Files_Post_Type::POST_TYPE, 'post_title' => $title, 'post_status' => 'draft' ) );
	$_POST = array(
		Dropoff_Files_Post_Type::NONCE => wp_create_nonce( 'dropoff_files_save_' . $id ),
		'dropoff_files'                => $fields + array( 'intro' => '', 'status' => 'open', 'password' => '' ),
	);
	wp_update_post( array( 'ID' => $id, 'post_status' => $status ) );
	$_POST     = array();
	$created[] = $id;
	return $id;
}

function clear_counters(): void {
	global $wpdb;
	$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'dropoff\\_files\\_rl\\_%'" ); // phpcs:ignore
}

const CHUNK = MB_IN_BYTES; // Smaller than the page's 8 MB, so even the samples go in several parts.

/** POSTs an endpoint action; returns [status, json data, cookies set]. */
function act( string $url, array &$cookies, string $action, array $fields = array() ): array {
	[ $status, $headers, $body ] = req( $url, $cookies, array( 'dropoff_files_action' => $action ) + $fields );
	$cookies = set_cookies( $headers ) + $cookies;
	$json    = json_decode( $body, true );
	return array( $status, is_array( $json ) ? ( $json['data'] ?? array() ) : array( 'raw' => substr( $body, 0, 200 ) ) );
}

function send_chunk( string $url, array &$cookies, int $id, int $offset, string $bytes ): array {
	return act( $url, $cookies, 'chunk', array( 'id' => $id, 'offset' => $offset, 'chunk' => new CURLStringFile( $bytes, 'blob', 'application/octet-stream' ) ) );
}

/** Full upload as the page does it. Returns [status of the last step, data, id]. */
function upload( string $url, array &$cookies, string $path, string $name ): array {
	$bytes = (string) file_get_contents( $path );
	[ $status, $data ] = act( $url, $cookies, 'init', array( 'name' => $name, 'size' => strlen( $bytes ) ) );
	if ( 200 !== $status ) {
		return array( $status, $data, 0 );
	}
	$id = (int) $data['id'];
	for ( $offset = 0; $offset < strlen( $bytes ); $offset += CHUNK ) {
		[ $status, $data ] = send_chunk( $url, $cookies, $id, $offset, substr( $bytes, $offset, CHUNK ) );
		if ( 200 !== $status ) {
			return array( $status, $data, $id );
		}
	}
	[ $status, $data ] = act( $url, $cookies, 'complete', array( 'id' => $id ) );
	return array( $status, $data, $id );
}

/**
 * Cookies of a logged-in administrator (user 1) for HTTP requests; nonces made in this process
 * after the call match that session. Destroyed by finish().
 */
function admin_cookies(): array {
	global $admin_session;
	$admin_session = WP_Session_Tokens::get_instance( 1 )->create( time() + HOUR_IN_SECONDS );
	$cookies       = array(
		SECURE_AUTH_COOKIE => wp_generate_auth_cookie( 1, time() + HOUR_IN_SECONDS, 'secure_auth', $admin_session ),
		AUTH_COOKIE        => wp_generate_auth_cookie( 1, time() + HOUR_IN_SECONDS, 'auth', $admin_session ),
		LOGGED_IN_COOKIE   => wp_generate_auth_cookie( 1, time() + HOUR_IN_SECONDS, 'logged_in', $admin_session ),
	);
	$_COOKIE[ LOGGED_IN_COOKIE ] = $cookies[ LOGGED_IN_COOKIE ];
	return $cookies;
}

/** Deletes the drop-offs made here (anything else on the site stays), prints the result. */
function finish(): never {
	global $created, $fails, $admin_session;
	if ( $admin_session ) {
		WP_Session_Tokens::get_instance( 1 )->destroy( $admin_session );
	}
	foreach ( $created as $id ) {
		wp_delete_post( $id, true );
	}
	clear_counters();
	echo $fails ? "\n{$fails} check(s) failed.\n" : "\nAll checks passed.\n";
	exit( $fails ? 1 : 0 );
}

wp_set_current_user( 1 );
if ( ! is_plugin_active( PLUGIN ) ) {
	activate_plugin( PLUGIN );
}
clear_counters();
