<?php
/**
 * Password form of a protected drop-off.
 *
 * @var string $title Drop-off title.
 * @var string $error Error message, or ''.
 */

defined( 'ABSPATH' ) || exit;
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<meta name="referrer" content="no-referrer">
<title><?php echo esc_html( '' !== $title ? $title : __( 'Drop-off', 'dropoff-files' ) ); ?></title>
<link rel="stylesheet" href="<?php echo esc_url( Dropoff_Files_Router::asset( 'page.css' ) ); ?>">
</head>
<body>
<main class="dof-page dof-centered">
	<form method="post" class="dof-password">
		<?php if ( '' !== $title ) : ?>
			<h1><?php echo esc_html( $title ); ?></h1>
		<?php endif; ?>
		<label for="dof-password"><?php esc_html_e( 'This page is protected. Enter the password to open it.', 'dropoff-files' ); ?></label>
		<input type="password" id="dof-password" name="dropoff_files_password" autocomplete="current-password" required autofocus>
		<?php if ( '' !== $error ) : ?>
			<p class="dof-error" role="alert"><?php echo esc_html( $error ); ?></p>
		<?php endif; ?>
		<button type="submit" class="dof-button"><?php esc_html_e( 'Open', 'dropoff-files' ); ?></button>
	</form>
</main>
</body>
</html>
