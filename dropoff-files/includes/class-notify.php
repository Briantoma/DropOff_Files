<?php
/**
 * Email to the owner when someone uploads: at most one per uploader per hour, no cron.
 *
 * Sent when the uploader's page reports that its queue is empty ("done", the end of a batch).
 * Files finished within the hour after an email wait for the next one. Safety net, for a tab
 * closed mid-batch: the hourly housekeeping (page and admin loads) sends what is still pending
 * once the uploader's last file is at least 15 minutes old.
 */

defined( 'ABSPATH' ) || exit;

final class Dropoff_Files_Notify {

	const WINDOW    = HOUR_IN_SECONDS;
	const SETTLE    = 15 * MINUTE_IN_SECONDS;
	const MAX_NAMES = 30;

	/**
	 * Emails the owner about this uploader's files not reported yet, unless an email went out
	 * less than an hour ago. Returns whether an email was sent.
	 */
	public static function maybe_send( int $uploader_id ): bool {
		global $wpdb;
		$files     = Dropoff_Files_Activator::files_table();
		$uploaders = Dropoff_Files_Activator::uploaders_table();
		$pending   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$files} WHERE uploader_id = %d AND status = 'ready' AND notified = 0", $uploader_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( ! $pending ) {
			return false;
		}
		// Claims the hour in one statement: two tabs finishing together send one email.
		$now   = current_time( 'mysql', true );
		$limit = gmdate( 'Y-m-d H:i:s', time() - self::WINDOW );
		$claim = $wpdb->query( $wpdb->prepare( "UPDATE {$uploaders} SET last_notified = %s WHERE id = %d AND ( last_notified IS NULL OR last_notified < %s )", $now, $uploader_id, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		if ( 1 !== $claim ) {
			return false;
		}
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$files} WHERE uploader_id = %d AND status = 'ready' AND notified = 0 ORDER BY id", $uploader_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "UPDATE {$files} SET notified = 1 WHERE id IN (" . implode( ',', array_map( static fn( $r ) => (int) $r->id, $rows ) ) . ')' ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$uploader = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$uploaders} WHERE id = %d", $uploader_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		[ $subject, $body ] = self::message( $uploader, $rows );
		return (bool) wp_mail( Dropoff_Files_Settings::notify_email(), $subject, $body );
	}

	/**
	 * Safety net: uploaders with unreported files, the last one finished at least 15 minutes ago.
	 */
	public static function send_pending(): void {
		global $wpdb;
		$files = Dropoff_Files_Activator::files_table();
		$ids   = $wpdb->get_col( $wpdb->prepare( "SELECT uploader_id FROM {$files} WHERE status = 'ready' AND notified = 0 GROUP BY uploader_id HAVING MAX(updated_at) < %s", gmdate( 'Y-m-d H:i:s', time() - self::SETTLE ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		foreach ( $ids as $id ) {
			self::maybe_send( (int) $id );
		}
	}

	/**
	 * @return array{0: string, 1: string} subject and plain-text body.
	 */
	public static function message( object $uploader, array $rows ): array {
		$dropoff_id = (int) $uploader->dropoff_id;
		$title      = Dropoff_Files_Post_Type::title( $dropoff_id );
		$site       = wp_specialchars_decode( (string) get_bloginfo( 'name' ), ENT_QUOTES );
		$count      = count( $rows );
		$bytes      = array_sum( array_map( static fn( $r ) => (int) $r->size, $rows ) );
		/* translators: 1: site name, 2: uploader name, 3: number of files, 4: drop-off title */
		$subject = sprintf( _n( '[%1$s] %2$s uploaded %3$d file to %4$s', '[%1$s] %2$s uploaded %3$d files to %4$s', $count, 'dropoff-files' ), $site, $uploader->name, $count, $title );

		$lines = array(
			/* translators: 1: uploader name, 2: drop-off title */
			sprintf( __( '%1$s uploaded to "%2$s":', 'dropoff-files' ), $uploader->name, $title ),
			'',
		);
		foreach ( array_slice( $rows, 0, self::MAX_NAMES ) as $r ) {
			$lines[] = '- ' . $r->stored_name . ' (' . size_format( (int) $r->size, 1 ) . ')';
		}
		if ( $count > self::MAX_NAMES ) {
			/* translators: %d: number of files not listed */
			$lines[] = sprintf( __( '…and %d more', 'dropoff-files' ), $count - self::MAX_NAMES );
		}
		/* translators: 1: number of files, 2: total size */
		array_push( $lines, '', sprintf( __( 'Total: %1$d files, %2$s.', 'dropoff-files' ), $count, size_format( $bytes, 1 ) ) );
		if ( '' !== trim( (string) $uploader->comment ) ) {
			array_push( $lines, '', __( 'General comment:', 'dropoff-files' ), $uploader->comment );
		}
		array_push( $lines, '', __( 'See and download the files:', 'dropoff-files' ), admin_url( 'post.php?post=' . $dropoff_id . '&action=edit' ) . '#dropoff-files-files' );
		array_push( $lines, '', __( 'At most one email per person per hour; files sent in between come in the next one.', 'dropoff-files' ) );
		return array( $subject, implode( "\n", $lines ) . "\n" );
	}
}
