<?php
/**
 * Phase 5 check: updates from GitHub releases, with GitHub's answers simulated inside WordPress
 * (pre_http_request). No network, nothing installed.
 *
 *   php tests/check-updater.php "/path/to/site/app/public"
 *
 * Needs dist/DropOff_Files_v<version>.zip (bin/build.sh). Restores the update settings afterwards.
 */

require __DIR__ . '/bootstrap.php';

$zip = dirname( __DIR__ ) . '/dist/DropOff_Files_v' . DROPOFF_FILES_VERSION . '.zip';
if ( ! is_file( $zip ) ) {
	fwrite( STDERR, "Build first: bin/build.sh\n" );
	exit( 2 );
}
$saved_option    = get_option( Dropoff_Files_Updater::OPTION );
$saved_transient = get_site_transient( Dropoff_Files_Updater::CACHE );

const FAKE_TOKEN = 'github_pat_FAKE_FOR_TESTS_0123456789';
const REPO_API   = 'https://api.github.com/repos/Briantoma/DropOff_Files';
const ASSET      = REPO_API . '/releases/assets/123';
const SIGNED     = 'https://objects.githubusercontent.com/signed-address?x=1';

$requests = array();
$release  = array();
$status   = 200;
add_filter(
	'pre_http_request',
	static function ( $pre, $args, $url ) use ( &$requests, &$release, &$status, $zip ) {
		$requests[] = array( $url, $args['headers'] ?? array() );
		$reply      = static fn( int $code, string $body = '', array $headers = array() ) => array( 'response' => array( 'code' => $code, 'message' => '' ), 'headers' => $headers, 'body' => $body, 'cookies' => array(), 'filename' => null );
		if ( REPO_API . '/releases/latest' === $url ) {
			return $reply( $status, (string) wp_json_encode( $release ) );
		}
		if ( ASSET === $url ) {
			return $reply( 302, '', array( 'location' => SIGNED ) );
		}
		if ( SIGNED === $url ) {
			copy( $zip, $args['filename'] ); // download_url() streams to a temporary file.
			return $reply( 200, '', array( 'content-length' => (string) filesize( $zip ) ) );
		}
		return $pre;
	},
	10,
	3
);

function release( string $tag, bool $with_zip = true ): array {
	return array(
		'tag_name'     => $tag,
		'body'         => "- New thing in $tag",
		'html_url'     => 'https://github.com/Briantoma/DropOff_Files/releases/' . $tag,
		'published_at' => '2026-11-12T10:00:00Z',
		'assets'       => $with_zip ? array( array( 'name' => 'DropOff_Files_' . $tag . '.zip', 'url' => ASSET ) ) : array( array( 'name' => 'notes.txt', 'url' => REPO_API . '/releases/assets/9' ) ),
	);
}

function check_for( array $rel, int $code = 200 ): object {
	global $release, $status;
	$release = $rel;
	$status  = $code;
	Dropoff_Files_Updater::latest( true );
	return ( new Dropoff_Files_Updater() )->inject( (object) array( 'response' => array(), 'no_update' => array() ) );
}

update_option( Dropoff_Files_Updater::OPTION, array( 'repo' => 'Briantoma/DropOff_Files', 'token' => FAKE_TOKEN ), false );
$base = Dropoff_Files_Updater::BASENAME;

echo "Finding releases\n";
$t = check_for( release( 'v9.1' ) );
check( '9.1' === ( $t->response[ $base ]->new_version ?? '' ) && ASSET === $t->response[ $base ]->package, 'newer release offered as an update, with its zip' );
check( 'Bearer ' . FAKE_TOKEN === ( $requests[0][1]['Authorization'] ?? '' ), 'GitHub asked with the token' );
$t = check_for( release( 'v' . DROPOFF_FILES_VERSION ) );
check( ! isset( $t->response[ $base ] ) && isset( $t->no_update[ $base ] ), 'same version: up to date (still listed, so auto-updates can be enabled)' );
$t = check_for( release( 'v0.0.9' ) );
check( ! isset( $t->response[ $base ] ), 'older release: no update' );
$t = check_for( release( 'v0.100' ) );
check( isset( $t->response[ $base ] ), '0.100 is newer than ' . DROPOFF_FILES_VERSION . ' (version order, not text order)' );

echo "Clear errors\n";
check_for( release( 'v9.2', false ) );
check( str_contains( Dropoff_Files_Updater::settings()['error'], 'DropOff_Files_vX.Y.zip' ), 'release without the zip: "' . Dropoff_Files_Updater::settings()['error'] . '"' );
check_for( array(), 404 );
check( str_contains( Dropoff_Files_Updater::settings()['error'], 'No release found' ), '404: "' . Dropoff_Files_Updater::settings()['error'] . '"' );
check_for( array( 'message' => 'Bad credentials' ), 401 );
check( str_contains( Dropoff_Files_Updater::settings()['error'], '401' ), 'expired token: "' . Dropoff_Files_Updater::settings()['error'] . '"' );

echo "Details and download\n";
check_for( release( 'v9.1' ) );
$info = ( new Dropoff_Files_Updater() )->details( false, 'plugin_information', (object) array( 'slug' => 'dropoff-files' ) );
check( 'DropOff Files' === $info->name && str_contains( $info->sections['changelog'], 'New thing in v9.1' ), '"View details": name and release notes' );
check( false === ( new Dropoff_Files_Updater() )->details( false, 'plugin_information', (object) array( 'slug' => 'other' ) ), 'other plugins untouched' );
$requests = array();
$file     = ( new Dropoff_Files_Updater() )->download( false, ASSET, null );
check( is_string( $file ) && is_file( $file ) && hash_file( 'sha256', $file ) === hash_file( 'sha256', $zip ), 'downloaded zip identical to dist/' . basename( $zip ) );
check( 'Bearer ' . FAKE_TOKEN === ( $requests[0][1]['Authorization'] ?? '' ) && 'application/octet-stream' === ( $requests[0][1]['Accept'] ?? '' ), 'asset requested with the token' );
check( SIGNED === ( $requests[1][0] ?? '' ) && ! isset( $requests[1][1]['Authorization'] ), 'signed address fetched without the token' );
is_string( $file ) && unlink( $file );
check( 'untouched' === ( new Dropoff_Files_Updater() )->download( 'untouched', 'https://downloads.wordpress.org/plugin/other.zip', null ), "another plugin's download untouched" );

echo "Admin bar menu (Update now only with nothing to install: never installs on a dev site)\n";
$admin = admin_cookies();
delete_site_transient( Dropoff_Files_Updater::CACHE );
update_option( Dropoff_Files_Updater::OPTION, array( 'repo' => 'Briantoma/DropOff_Files', 'token' => '' ), false );
[ $status, , $body ] = req( admin_url( 'edit.php?post_type=dropoff_files' ), $admin );
check( 200 === $status && str_contains( $body, 'DropOff Files v' . DROPOFF_FILES_VERSION ) && str_contains( $body, 'Check for updates now' ), 'version and "Check for updates now" in the admin bar on drop-off screens' );
[ , , $body ] = req( admin_url( 'index.php' ), $admin );
check( ! str_contains( $body, 'DropOff Files v' ), 'not on other screens' );
[ $status, $headers ] = req( admin_url( 'admin-post.php?action=dropoff_files_check_updates&_wpnonce=' . wp_create_nonce( 'dropoff_files_check_updates' ) ), $admin );
check( 302 === $status, 'Check for updates now: asks GitHub, comes back' );
[ $status ] = req( admin_url( 'admin-post.php?action=dropoff_files_update_now&_wpnonce=bad' ), $admin );
check( 403 === $status, 'Update now refused without its nonce' );
[ $status ] = req( admin_url( 'admin-post.php?action=dropoff_files_update_now&_wpnonce=' . wp_create_nonce( 'dropoff_files_update_now' ) ), $admin );
wp_cache_flush();
[ , , $body ] = req( admin_url( 'edit.php?post_type=dropoff_files' ), $admin );
check( 302 === $status && str_contains( $body, 'The update failed' ) && is_link( WP_PLUGIN_DIR . '/dropoff-files' ) && is_plugin_active( Dropoff_Files_Updater::BASENAME ), 'Update now with nothing to install: clear notice, plugin untouched and active' );

false === $saved_option ? delete_option( Dropoff_Files_Updater::OPTION ) : update_option( Dropoff_Files_Updater::OPTION, $saved_option, false );
false === $saved_transient ? delete_site_transient( Dropoff_Files_Updater::CACHE ) : set_site_transient( Dropoff_Files_Updater::CACHE, $saved_transient );
finish();
