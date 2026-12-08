# DropOff Files

A WordPress plugin for collecting photos and videos from invited people.

Each drop-off has a secret page. Invited people open it, enter their name and upload their images and videos. Each person sees only their own files. The site owner sees everything, grouped by person, and downloads it, one file at a time or as ZIP archives.

## Features

- Secret link per drop-off, optional password, open or closed. Regenerating the link makes the old one answer "not found".
- Uploads in 8 MB chunks, two files at a time, with progress, retry and cancel. Files are kept byte for byte, never recompressed.
- Accepted types: JPEG, PNG, HEIC, TIFF (up to 500 MB each), MP4 and MOV (up to 2 GB each). The real type is checked on the server.
- "My files" for each uploader: thumbnails, full-screen viewer, delete, a comment per file and one general comment. A personal link opens the same files on another device.
- Admin: a gallery per person with comments, sorting, single downloads, "Rename to comment", and ZIP archives built in short steps (store mode, ZIP64, with a `comments.txt`).
- Per-uploader and plugin-wide limits, disk usage, an email to the owner after uploads (at most one per hour per person).
- Updates itself from this repository's GitHub releases.
- No third-party resources on the public page, no tracking, no build step.

## Requirements

- WordPress 6.5 or later
- PHP 8.2 or later
- GD for the admin thumbnails (optional: without it, the originals are shown)

Built to fit small shared hosting: every request stays under 128 MB and well under a 165-second time limit, and nothing depends on cron.

## Install

1. Download `DropOff_Files_vX.Y.zip` from the [latest release](https://github.com/Briantoma/DropOff_Files/releases/latest).
2. In WordPress, go to Plugins → Add New → Upload Plugin, choose the zip and activate it.
3. Create a drop-off under **Drop-offs**, then copy its secret link and send it to the people you invite.

Later versions appear on the Plugins screen like any other update.

## Development

The `tests/` folder holds PHP scripts that check a local WordPress site over HTTP:

```sh
php tests/check-upload.php /path/to/wordpress /path/to/sample-files
```

`bin/build.sh` makes the release zip and `bin/release.sh` publishes it as a GitHub release.

## License

[MIT](LICENSE)
