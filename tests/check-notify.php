<?php
/**
 * Phase 5 check: owner emails, on a local WordPress whose mail goes to Mailpit (Local by Flywheel).
 *
 *   php tests/check-notify.php "/path/to/site/app/public" /path/to/samples [mailpit API base]
 *
 * Mailpit's API defaults to http://localhost:10000. Only emails about this run's drop-off are
 * looked at; nothing is deleted from Mailpit. Never run it on production.
 */

require __DIR__ . '/bootstrap.php';

$samples = rtrim( $argv[2] ?? '', '/' );
$mailpit = rtrim( $argv[3] ?? 'http://localhost:10000', '/' );
$title   = 'Notify test ' . wp_generate_password( 6, false );

/** Emails about this run's drop-off, oldest first: [subject, to, text]. */
function mails(): array {
	global $mailpit, $title;
	usleep( 700000 );
	$list = json_decode( (string) file_get_contents( $mailpit . '/api/v1/search?limit=50&query=' . rawurlencode( 'subject:"' . $title . '"' ) ), true );
	$out  = array();
	foreach ( array_reverse( $list['messages'] ?? array() ) as $m ) {
		$full  = json_decode( (string) file_get_contents( $mailpit . '/api/v1/message/' . $m['ID'] ), true );
		$out[] = array( $m['Subject'], $m['To'][0]['Address'] ?? '', (string) ( $full['Text'] ?? '' ) );
	}
	return $out;
}

function backdate_last_notified( object $uploader, int $seconds ): void {
	global $wpdb;
	$wpdb->update( Dropoff_Files_Activator::uploaders_table(), array( 'last_notified' => gmdate( 'Y-m-d H:i:s', time() - $seconds ) ), array( 'id' => (int) $uploader->id ) );
}

$saved = get_option( Dropoff_Files_Settings::OPTION );
update_option( Dropoff_Files_Settings::OPTION, array( 'notify_email' => 'owner-check@example.test' ) + Dropoff_Files_Settings::get() );

$d    = make_dropoff( $title, 'publish', array() );
$url  = Dropoff_Files_Post_Type::page_url( $d );
$anna = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Anna' ) )[1] );
$site = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );

echo "End of a batch\n";
upload( $url, $anna, "$samples/s.jpg", 'one.jpg' );
upload( $url, $anna, "$samples/s.png", 'two.png' );
check( array() === mails(), 'no email while uploading (only at the end of the batch)' );
[ , $data ] = act( $url, $anna, 'done' );
$m = mails();
check( true === ( $data['sent'] ?? null ) && 1 === count( $m ), 'one email after "done"' );
check( "[$site] Anna uploaded 2 files to $title" === ( $m[0][0] ?? '' ), 'subject: ' . ( $m[0][0] ?? '' ) );
check( 'owner-check@example.test' === ( $m[0][1] ?? '' ), 'sent to the notification address of the settings' );
$text = $m[0][2] ?? '';
check( str_contains( $text, '- one.jpg (' ) && str_contains( $text, '- two.png (' ) && str_contains( $text, 'post.php?post=' . $d . '&action=edit' ), 'lists the files and links to the drop-off' );

echo "At most one per hour\n";
upload( $url, $anna, "$samples/s.jpg", 'three.jpg' );
[ , $data ] = act( $url, $anna, 'done' );
check( false === ( $data['sent'] ?? null ) && 1 === count( mails() ), 'second batch within the hour: no email' );
$anna_row = Dropoff_Files_Uploaders::by_key( $d, $anna[ Dropoff_Files_Uploaders::key_cookie( $d ) ] );
backdate_last_notified( $anna_row, HOUR_IN_SECONDS + 60 );
upload( $url, $anna, "$samples/s.jpg", 'four.jpg' );
act( $url, $anna, 'general_comment', array( 'comment' => 'Day 2 only.' ) );
act( $url, $anna, 'done' );
$m    = mails();
$text = $m[1][2] ?? '';
check( 2 === count( $m ) && str_contains( $m[1][0], 'uploaded 2 files' ) && str_contains( $text, 'three.jpg' ) && str_contains( $text, 'four.jpg' ) && ! str_contains( $text, 'one.jpg' ), 'an hour later: the waiting file and the new one, not the old ones' );
check( str_contains( str_replace( "\r\n", "\n", $text ), "General comment:\nDay 2 only." ), 'includes the general comment' );

echo "Two tabs finishing together\n";
backdate_last_notified( $anna_row, HOUR_IN_SECONDS + 60 );
upload( $url, $anna, "$samples/s.jpg", 'five.jpg' );
$multi   = curl_multi_init();
$handles = array();
foreach ( array( 1, 2, 3 ) as $i ) {
	$ch = curl_init( $url );
	curl_setopt_array( $ch, array( CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => false, CURLOPT_SSL_VERIFYHOST => 0, CURLOPT_COOKIE => http_build_query( $anna, '', '; ', PHP_QUERY_RFC3986 ), CURLOPT_POSTFIELDS => array( 'dropoff_files_action' => 'done' ) ) );
	curl_multi_add_handle( $multi, $ch );
	$handles[] = $ch;
}
do {
	curl_multi_exec( $multi, $active );
	curl_multi_select( $multi );
} while ( $active );
$sent = array_sum( array_map( static fn( $ch ) => (int) ( json_decode( (string) curl_multi_getcontent( $ch ), true )['data']['sent'] ?? 0 ), $handles ) );
check( 1 === $sent && 3 === count( mails() ), '3 simultaneous "done": exactly one email' );

echo "Safety net (tab closed before the end)\n";
$bob = set_cookies( req( $url, array(), array( 'dropoff_files_action' => 'name', 'dropoff_files_name' => 'Bob' ) )[1] );
[ , $data ] = upload( $url, $bob, "$samples/s.jpg", 'bob.jpg' );
// The housekeeping runs on a page load (mail goes out through the web server's PHP).
delete_transient( 'dropoff_files_cleanup' );
req( $url, $bob );
check( 3 === count( mails() ), 'housekeeping waits while the last file is under 15 minutes old' );
$wpdb->update( Dropoff_Files_Files::table(), array( 'updated_at' => gmdate( 'Y-m-d H:i:s', time() - 20 * MINUTE_IN_SECONDS ) ), array( 'id' => (int) $data['file']['id'] ) );
delete_transient( 'dropoff_files_cleanup' );
req( $url, $bob );
$m = mails();
check( 4 === count( $m ) && str_contains( $m[3][0], 'Bob uploaded 1 file to' ), "then sends Bob's email (" . ( $m[3][0] ?? 'none' ) . ')' );

echo "Long lists\n";
$rows = array_map( static fn( $i ) => (object) array( 'stored_name' => "f$i.jpg", 'size' => 1000 ), range( 1, 35 ) );
[ $subject, $body ] = Dropoff_Files_Notify::message( $anna_row, $rows );
check( str_contains( $body, '- f30.jpg' ) && ! str_contains( $body, '- f31.jpg' ) && str_contains( $body, '…and 5 more' ) && str_contains( $subject, '35 files' ), '30 names, then "…and 5 more"' );

update_option( Dropoff_Files_Settings::OPTION, $saved );
finish();
