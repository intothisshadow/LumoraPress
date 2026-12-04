# Troubleshooting

## The installer redirects back to `/install/` in a loop

`config/config.php` was not written. Check that the web server user can write to the `config/` directory, and check `storage/logs/error.log` for the underlying exception.

## "Unable to connect to the database"

The database host, port, name, user, or password entered in step 1 of the installer are incorrect, or the MySQL/MariaDB server is not reachable from the web server. Verify the credentials with a separate MySQL client before retrying.

## "User already has more than 'max_user_connections' active connections"

On a working site, this entry in **Maintenance** &rsaquo; **Logs** means more requests were running at once than your host's connection limit allows. The credentials are fine. Lumora Press tries once more after a short wait, then asks the visitor to try again shortly. Repeats of the same error are logged at most once a minute, and the next entry says how many were left out. See [Database connection errors](CLOUDFLARE.md#database-connection-errors) for how to check the limit and what to do.

## "Direct access is not permitted." on `/admin/`, or a web server 404 on `/admin/login`

The front page loads, but the admin area doesn't. Both symptoms mean the web server isn't sending requests to `index.php`, so the rewrite rules in the root `.htaccess` aren't running. Check, in order:

- **The `.htaccess` file wasn't uploaded.** Files whose names start with a dot are hidden by default in many file managers and FTP clients, so they're easily skipped when uploading or extracting. Turn on "show hidden files" and make sure `.htaccess` sits in the same folder as `index.php`.
- **The host ignores `.htaccess`.** On Apache, `mod_rewrite` must be enabled and `AllowOverride` must allow it (`AllowOverride All`) for the folder. On shared hosting, ask your host.
- **The server isn't Apache or LiteSpeed.** On nginx and similar servers `.htaccess` is never read, so the same rule (send every request that isn't an existing file to `index.php`) has to be added to the server's own configuration.

The installer's final screen warns about the first two cases when it can detect them.

## Blank page / 500 error with no message

Debug mode is off by default in generated configurations. Set `'debug' => true` in `config/config.php` temporarily to see a full stack trace, and check `storage/logs/error.log` for the same detail. Never leave debug mode on in production — it can expose file paths and internal state to visitors.

## "There has been a critical error on this website", or a broken plugin or theme

A plugin or theme caused a fatal error. Lumora Press emails the address in Settings &rsaquo; General a recovery link. Open it within 24 hours and sign in as an administrator: the failing plugin or theme is paused for you only, and the **Plugins** or **Appearance** &rsaquo; **Themes** screen shows the error. Deactivate or fix it, or choose **Resume** to load it again, then **Exit Recovery Mode**.

If no email arrives (no administrator email, no site address saved, or your server can't send mail), check `storage/logs/error.log` for the file that failed, then rename or delete that folder under `content/plugins/` or `content/themes/` over FTP, SSH, or your hosting file manager. A renamed plugin is deactivated the next time you open the Plugins screen; a missing theme is replaced by Lumora Classic. If Lumora Classic itself is damaged, upload it again from the release ZIP.

## Uploaded files are rejected

Uploads are limited to a fixed list of file types: images (JPG, PNG, GIF, WebP, ICO), documents (PDF, DOC, DOCX, RTF, ODT, TXT, CSS, XML, JSON), archives (ZIP, RAR, 7Z), audio (MP3, OGG, WAV, M4A), video (MP4, WebM, MOV), and WebVTT captions (VTT), up to 100 MB each. The real type of the file is checked, not just its extension, so a file renamed to a permitted extension is still refused. SVG is deliberately not accepted, because a browser runs any script inside an SVG when it is opened directly. A file can also be refused by your server's own limits (`upload_max_filesize` and `post_max_size` in `php.ini`), which are often lower than 100 MB.

## A theme or plugin function isn't available

Procedural helpers (`add_action`, `get_header`, `register_sidebar`, `nav_menu`, `esc_html`, `__`, etc.) are only available after `include/bootstrap.php` has run. Plugins and theme `functions.php` files are loaded during bootstrap, before routing — do not call these helpers from code that executes earlier (e.g. `config/config.php` itself).

## Log files

Application errors are logged to `storage/logs/error.log`. This directory is denied direct web access; read it via SSH/SFTP or your hosting control panel's file manager.
