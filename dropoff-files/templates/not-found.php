<?php
/**
 * 404 for unknown, regenerated, closed or unpublished drop-offs. Says nothing about which case it is.
 */

defined( 'ABSPATH' ) || exit;
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?php esc_html_e( 'Not found', 'dropoff-files' ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( Dropoff_Files_Router::asset( 'page.css' ) ); ?>">
</head>
<body>
<main class="dof-page dof-centered">
	<p><?php esc_html_e( 'This page does not exist or is no longer available.', 'dropoff-files' ); ?></p>
</main>
</body>
</html>
