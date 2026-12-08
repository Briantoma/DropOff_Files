<?php
/**
 * The drop-off page.
 *
 * @var string      $title    Drop-off title.
 * @var string      $intro    Intro text (plain text).
 * @var string      $name     Name of this browser's uploader, or ''.
 * @var object|null $uploader This browser's uploader, null before the first upload.
 * @var string      $personal Personal link, or ''.
 * @var bool        $editing  Show the name form.
 * @var string      $error    Error of the name form, or ''.
 * @var array       $data     Data of the page script (Dropoff_Files_Router::page_data()).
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
<script src="<?php echo esc_url( Dropoff_Files_Router::asset( 'viewer.js' ) ); ?>" defer></script>
<script src="<?php echo esc_url( Dropoff_Files_Router::asset( 'page.js' ) ); ?>" defer></script>
<script src="<?php echo esc_url( Dropoff_Files_Router::asset( 'confetti.js' ) ); ?>" defer></script>
</head>
<body>
<main class="dof-page">
	<header>
		<h1><?php echo esc_html( '' !== $title ? $title : __( 'Drop-off', 'dropoff-files' ) ); ?></h1>
		<?php if ( '' !== $intro ) : ?>
			<p class="dof-intro"><?php echo nl2br( esc_html( $intro ) ); ?></p>
		<?php endif; ?>
	</header>

	<section class="dof-name" aria-label="<?php esc_attr_e( 'Your name', 'dropoff-files' ); ?>">
		<?php if ( $editing ) : ?>
			<form method="post" class="dof-name-form">
				<input type="hidden" name="dropoff_files_action" value="name">
				<label for="dof-name"><?php esc_html_e( 'Your name', 'dropoff-files' ); ?></label>
				<div class="dof-row">
					<input type="text" id="dof-name" name="dropoff_files_name" value="<?php echo esc_attr( $name ); ?>" maxlength="<?php echo (int) Dropoff_Files_Uploaders::NAME_MAX; ?>" autocomplete="name" required <?php echo '' === $name ? 'autofocus' : ''; ?>>
					<button type="submit" class="dof-button"><?php esc_html_e( 'Save', 'dropoff-files' ); ?></button>
				</div>
				<?php if ( '' !== $error ) : ?>
					<p class="dof-error" role="alert"><?php echo esc_html( $error ); ?></p>
				<?php endif; ?>
				<p class="dof-hint"><?php esc_html_e( 'Shown to the owner of this page next to your files.', 'dropoff-files' ); ?></p>
			</form>
		<?php else : ?>
			<p>
				<?php
				/* translators: %s: the uploader's name */
				printf( esc_html__( 'Uploading as %s', 'dropoff-files' ), '<strong>' . esc_html( $name ) . '</strong>' );
				?>
				· <a href="?change=name"><?php esc_html_e( 'change', 'dropoff-files' ); ?></a>
			</p>
		<?php endif; ?>
	</section>

	<section class="dof-upload" aria-label="<?php esc_attr_e( 'Upload', 'dropoff-files' ); ?>">
		<?php if ( '' !== $name ) : ?>
			<label class="dof-drop" id="dof-drop">
				<input type="file" id="dof-input" multiple accept=".jpg,.jpeg,.png,.heic,.tif,.tiff,.mp4,.mov,image/jpeg,image/png,image/heic,image/tiff,video/mp4,video/quicktime">
				<strong><?php esc_html_e( 'Drop photos and videos here, or tap to choose', 'dropoff-files' ); ?></strong>
				<span><?php esc_html_e( 'JPEG, PNG, HEIC, TIFF up to 500 MB · MP4, MOV up to 2 GB. Files are kept exactly as they are, never compressed.', 'dropoff-files' ); ?></span>
			</label>
			<ul class="dof-queue" id="dof-queue" aria-live="polite"></ul>
		<?php else : ?>
			<p class="dof-hint"><?php esc_html_e( 'Enter your name above to start uploading.', 'dropoff-files' ); ?></p>
		<?php endif; ?>
	</section>

	<section class="dof-mine" aria-labelledby="dof-mine-title">
		<h2 id="dof-mine-title"><?php esc_html_e( 'My files', 'dropoff-files' ); ?></h2>
		<p class="dof-hint"><?php esc_html_e( 'Only you see these files, and the person who invited you.', 'dropoff-files' ); ?></p>
		<ul class="dof-files" id="dof-files"></ul>
	</section>

	<section class="dof-general" id="dof-general" <?php echo $uploader ? '' : 'hidden'; ?>>
		<label for="dof-general-text"><strong><?php esc_html_e( 'General comment', 'dropoff-files' ); ?></strong></label>
		<textarea id="dof-general-text" rows="3" maxlength="<?php echo (int) Dropoff_Files_Upload::GENERAL_MAX; ?>" placeholder="<?php esc_attr_e( 'Anything to say about your files as a whole (optional)', 'dropoff-files' ); ?>"></textarea>
		<span class="dof-saved" aria-live="polite"></span>
	</section>

	<section class="dof-personal" id="dof-personal" <?php echo '' !== $personal ? '' : 'hidden'; ?>>
		<h2><?php esc_html_e( 'Your personal link', 'dropoff-files' ); ?></h2>
		<p><?php esc_html_e( 'Bookmark it to see your files on another device. Anyone holding this link can see and delete your files: keep it to yourself.', 'dropoff-files' ); ?></p>
		<div class="dof-row">
			<input type="text" readonly class="dof-link" value="<?php echo esc_attr( $personal ); ?>" aria-label="<?php esc_attr_e( 'Your personal link', 'dropoff-files' ); ?>">
			<button type="button" class="dof-button dof-copy" data-copied="<?php esc_attr_e( 'Copied', 'dropoff-files' ); ?>"><?php esc_html_e( 'Copy', 'dropoff-files' ); ?></button>
		</div>
	</section>
	<script type="application/json" id="dof-data"><?php echo wp_json_encode( $data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE ); ?></script>
</main>
</body>
</html>
