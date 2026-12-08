# Changelog

## 0.13 — 2026-12-08

- Open source under the MIT license (LICENSE file, in the repository and the plugin zip). The repository is now public, and this is its first published version.
- Updates no longer need a GitHub token: the "Access token" setting is now optional, for a private fork only. A token already saved keeps working.
- A README describes the plugin, its requirements and how to install it.

## 0.12 — 2026-11-18

- Admin, Files box: a "Sort by" menu next to "Expand all · Collapse all" orders the box by Name (as before), Newest first or Oldest first.
  - The date orders sort each person's files by upload, and the people by their latest upload, so whoever uploaded last comes first with Newest first.
  - The order changes instantly. This browser remembers the choice for every drop-off.
  - In the full-screen viewer, the arrows follow the order on screen.
- The drop-off page and the ZIPs keep their order.

## 0.11 — 2026-11-16

- Admin, Files box: "Rename all to comment" in each person's section renames, in one click and after a confirmation, every file of theirs that has a comment, in the same way as "Rename to comment" on a single file.
  - Files without a comment keep their names.
  - When two comments are the same, the older file gets "comment.jpg" and the next one "comment (2).jpg".
  - A comment that would make an unsafe name is skipped.
  - A notice says how many files were renamed and which were skipped, and why.
  - The person's ZIP and the drop-off's ZIP are built again.
- Renaming a file that is already named after its comment, such as "comment (2).jpg", now leaves it as it is instead of moving it to "comment (3).jpg".

## 0.10 — 2026-11-12

- Drop-off page: files dropped anywhere on the window are added, not only on the upload area. The whole window is outlined while files are dragged over it.
- Drop-off page: a picture's comment can be written or changed in the full-screen viewer. It is saved when you leave the box (or move to another picture), and the list below shows it. The arrow keys move the cursor while you type.
- Admin, Files box: the gallery loads small thumbnails (400 px JPEG copies) instead of the originals, so it opens much faster. Each copy is made by the server the first time it is shown and kept next to that person's files, then deleted with the file. Originals are only read, never changed. Photos taken sideways are turned upright when the server can read their rotation. If a copy cannot be made, for example a huge picture on a server without enough memory, the original is shown as before. Clicking a picture still opens the original.
- Admin: Drop-offs is now first in the sidebar.
- Admin, Access box: "View gallery" under Copy opens the drop-off page in a new tab. It follows a regenerated link.
- Settings, Disk usage: "Clear all ZIPs" deletes every ZIP of every drop-off, after a confirmation, to free space. Uploaded files are not touched, and ZIPs can be built again.
- Admin, Files box: "Rename to comment" under a file that has a comment renames it after the comment's first line, keeping its extension. Characters that file names cannot hold are dropped, and a name already taken becomes "name (2).jpg". Only the name changes, never the content. The person sees the new name, and ZIPs containing the file are built again. A comment that would make an unsafe name (such as "something.php") is refused.

## 0.9 — 2026-11-12

- Picture viewer, on the drop-off page and in the admin's Files box: ‹ › buttons, the left and right arrow keys, or a swipe on a phone go to the previous or next picture (wrapping around), with its name, its position ("2 / 5") and its comment underneath. × or Esc closes it. In the admin, the arrows go through the pictures of the same person. The viewer is now fully opaque, and a picture shows only once loaded, never under the previous one's name.
- Admin, each person's section: "Copy personal link" opens the drop-off page as that person (their files, comments and uploads). Their key is now kept encrypted (like the drop-off password) instead of only as a fingerprint. For people who uploaded before 0.9, the link becomes available after their next visit to the page.
- Database version 4 (a column added on update).

## 0.8 — 2026-11-11

- Drop-off screen, Files box: each person's files now show as a gallery. JPEG and PNG appear as pictures (click to see one large; Esc or a click closes it), other types show their type. Under each one: its name (click to download), size, date and comment, and Delete.
- Each person is a section you can open or close; "Expand all" and "Collapse all" above them. With several people they start closed, and each section remembers whether you left it open (in this browser).
- Updates never touch uploaded files: a new check fingerprints every file under wp-content/uploads/dropoff-files/ (uploads, ZIPs, round images), runs what an update runs (deactivation, reactivation, every database upgrade), and finds them all identical. The release zip holds only the plugin folder.

## 0.7 — 2026-11-11

- Falling decoration, chosen per drop-off in a new "Falling decoration" box: Confetti (the default), Round image, Both, or Nothing.
- Round image: choose a JPEG, PNG or WebP (20 MB at most). A window shows it under a round mask: drag to move, slider or mouse wheel to zoom, then Save. Reframe reopens it later from the same original; Remove deletes it. It is cut in the browser into a small round picture (256 px), so no image library is needed on the server.
- On the page, the round images fall like snowflakes, rolling as they drop, fewer on a phone. "Round image" or "Both" without an image shows confetti. Nothing falls for visitors who ask for reduced motion.
- The images live in the drop-off's private folder: they follow a regenerated link and are deleted with the drop-off. A protected drop-off shows them only after the password.

## 0.6 — 2026-11-11

- Drop-off page: tap a JPEG or PNG in "My files" to see it large (the original, fitted to the screen); tap anywhere or press Esc to close.
- Drop-off page: confetti drifting gently down behind the content. Off for visitors whose device asks for reduced motion.
- Admin bar, on the plugin's screens: "DropOff Files v0.6" with a menu: the last update check, "Update now" when a newer version exists (installs and comes back to the same screen, the plugin stays active), and "Check for updates now".
- Fixed: deleting the plugin with "Delete data on uninstall" checked left the cached GitHub release behind.

## 0.5.1 — 2026-11-11

- Settings → Updates: a pasted token that does not look like a GitHub token (a space inside, a cut-off copy) now shows "The token was not saved" instead of being dropped silently.

## 0.5 — 2026-11-11

Phase 5: owner email and automatic updates.

- Email to the owner when someone uploads, sent at the end of their batch (when their page has nothing left to send): the drop-off, the person, the files (up to 30 names), total size, their general comment and a link to the drop-off's admin screen. Sent to the notification address in Settings.
- At most one email per person per hour. Files finished within the hour come in the next email. Two tabs finishing together send one email.
- No cron: if someone closes the page before the end, the email goes out on a later page or admin visit, once their last file is 15 minutes old.
- Updates from the GitHub releases of the plugin's private repository: Settings → Updates takes the repository and a read-only token (saved, never shown again), then "Save and check now". New versions appear on the Plugins screen with "Update now", "View details" and auto-updates.
- `bin/release.sh` publishes the current version as a GitHub release with its zip and changelog.
- Database version 3 (a column added on update); files uploaded before are not announced.

## 0.4 — 2026-11-11

Phase 4: the owner's side.

- "Files" box on each drop-off's edit screen: one block per uploader (name, file count, total size, general comment), then each file with its size, date and comment. The drop-off list shows uploaders · files · size.
- Download a single file: click its name. Sent as an attachment, resumable if interrupted.
- Delete a file, or an uploader with all their files. Deleting the whole drop-off with its files stays Trash → Delete permanently. Downloads keep working while a drop-off is closed.
- ZIP of each uploader's files and of the whole drop-off: Build ZIP, then Download ZIP (size), or Delete ZIP.
  - Store mode, no compression; ZIP64 beyond 4 GB.
  - Built in steps of at most 45 seconds of copying, chained by the admin page with a progress bar. Large files are copied in 64 MB pieces, so no request comes near the 120-second goal. A request cut mid-copy is recovered by the next step.
  - In the drop-off ZIP, one folder per uploader name ("Marie (2)" when two share a name).
  - `comments.txt` (UTF-8, Windows line endings): general comments per uploader, then one line per file "filename – name – comment".
  - Deleted automatically when its files, comments or uploader names change; never served stale.
  - Served directly by Apache from a secret folder (two random parts in the URL), download forced, noindex, no listing. ZIPs count in "Disk usage" but not toward the upload cap.
- Uploads now store each file's CRC32 (database version 2, column added on update). Files uploaded before get it computed while their first ZIP is built.

## 0.3 — 2026-11-11

Phase 3: uploads and "My files".

- Upload on the drop-off page: drop files or tap to choose. JPEG, PNG, HEIC, TIFF up to 500 MB, MP4 and MOV up to 2 GB. Files are stored byte for byte.
- Sent in 8 MB parts, 2 files at a time, with a progress bar per file. A failed part is retried automatically (after 1, 3 and 10 seconds), then a Retry button resumes where the server stopped. Cancel stops a file and frees its space. Leaving the page during an upload asks for confirmation.
- The real type is checked on the server from the file's content, plus the extension list. A PHP or SVG file renamed .jpg or .png, a name like photo.php.jpg, and any other type are refused with a clear message.
- The same name twice from the same person is saved as "name (2).ext", never overwritten. Names are compared without case. Different people have separate folders.
- Limits checked on the server before each upload: files and size per person and drop-off, and the plugin-wide disk cap. Uploads in progress count, so parallel uploads cannot slip past a limit.
- "My files": your own files only, newest first. JPEG and PNG show a thumbnail (the original, scaled by the browser, loaded lazily); HEIC, TIFF, MP4 and MOV show their type. Name, size, date, Delete, and an optional comment per file (500 characters), saved as you leave the field.
- One optional general comment per person for the drop-off.
- The personal link and the general comment appear after the first upload, without reloading.
- Uploads left unfinished for a day are cleaned up when the page or the admin is opened, with no cron. Deleting a drop-off also removes the partial files of its uploads in progress.
- Fixed: a JSON answer of the page could carry WordPress's 404 status.

## 0.2 — 2026-11-11

Phase 2: the public page. Uploads come in phase 3.

- Each drop-off answers at `/dropoff/{secret token}/`: a standalone dark page (no theme, system fonts, nothing loaded from another site) with the title, intro text and name.
- A wrong token, a regenerated link, a closed drop-off or one that is not published all get the same plain "not found" page.
- Password: asked before the page shows. Once entered it is remembered 30 days. Changing the password asks everyone for it again. At most 5 attempts per visitor per 10 minutes and 50 per drop-off per hour.
- Name: asked once, remembered by the browser, shown as "Uploading as Marie · change". Changing it also renames the uploader.
- Personal link (`/dropoff/{token}/?u={key}`), shown once the person has uploaded: opening it on another device makes that browser the same uploader, then removes the key from the address bar. It still asks for the password if there is one.
- Cookies (uploader, name, password) are set by the server, HttpOnly, limited to `/dropoff/`, and named after the drop-off, so regenerating the link keeps everyone in. Regenerating kills old personal links.
- Headers on every public response: noindex, no referrer, no caching, no framing, and a Content-Security-Policy that only allows this site.
- Deactivating the plugin removes the `/dropoff/` URL rule; reactivating brings it back.

## 0.1 — 2026-11-11

Phase 1: skeleton, drop-offs, settings, storage. No public page yet (phase 2).

- "Drop-offs" menu, visible to administrators only. A drop-off has a title, an optional intro text, a secret link (Copy, Regenerate), an optional password and an Open / Closed status. Hidden from the public site, search, REST API and sitemap.
- The secret link is a random 22-character token. Regenerate replaces it at once; files and uploaders are kept.
- Only a published, Open drop-off will answer at its link; drafts count as closed.
- The password is stored hashed, plus an encrypted copy so it can be shown again in the editor (never in clear).
- Settings: files and size per uploader (default 200 files / 10 GB), plugin-wide disk cap (default 30 GB), notification email (default: the WordPress admin email), disk space used with Recalculate, "Delete data on uninstall".
- Storage under `wp-content/uploads/dropoff-files/` with a randomly named private folder denied to the web; no listing, no script execution, noindex.
- Deleting a drop-off permanently (from the Trash) deletes its files and records. Trashing keeps everything.
- Deactivating keeps everything. Deleting the plugin removes data only when "Delete data on uninstall" is checked.
