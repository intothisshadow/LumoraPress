# Lumora Gallery Shortcodes

Embed albums and images from one or more separately-installed [Lumora Gallery](https://coding.unloved-heart.net/scripts/lumoragallery) sites into Lumora Press posts and pages.

This is an **optional integration plugin**. Lumora Press remains fully functional with it deactivated, and Lumora Gallery is never required or assumed installed. Lumora Gallery has no API of its own, so this plugin reads its database directly, read-only, via one or more separately-configured connections entered on its own Settings screen (Plugins &rsaquo; Lumora Gallery &rsaquo; Settings). No changes to a Lumora Gallery installation are required for this half of the integration.

## Shortcodes

- `[lumora_gallery_album album_id="12"]` (or `folder="some-album"`) — every image in the given album.
- `[lumora_gallery_album album_id="12" count="5"]` — the newest 5 images in that album.
- `[lumora_gallery_album album_id="12,7,15"]` — every image across multiple albums combined (comma-separated ids). Adding `count` shows the newest N images across those albums instead. `folder` is ignored once more than one `album_id` is given.
- `[lumora_gallery_album image_id="4,9,12"]` — one or more specific images, by id (comma-separated). `album_id`/`folder` are optional here — an image id is already globally unique — and only affect which album the "View album" link points at.
- `[lumora_gallery_newest count="10"]` — the newest 10 images across the entire gallery (every public album).
- `gallery="xena-archive"` on either shortcode picks which configured Gallery connection to read from, by its slug — only needed once more than one connection is configured; omitted, it uses whichever connection is marked Default. `album_id`/`image_id` in one shortcode instance always resolve against that same connection.
- `no_album_info="1"` on either shortcode drops the title and "View album"/"View gallery" link, leaving just the bare thumbnails — e.g. `[lumora_gallery_album album_id="12" no_album_info="1"]`.

Every thumbnail links to the real full-size image and opens it in Lumora Press's own existing PhotoSwipe lightbox — the same one every other gallery in Lumora Press uses, no extra JavaScript needed. Each rendered block also links back to the album below the images — or, for the multi-album and newest-across-the-gallery variants (no single album to link to), the Gallery site itself — unless `no_album_info="1"` is given, which omits that link entirely.

Only public albums and approved images are ever shown — this plugin has no concept of a Gallery user account or login, so it only ever reads what a logged-out Gallery visitor could see.

Available to whoever can already edit the post/page a shortcode is typed into — no separate role/capability gate, the same as every other shortcode in Lumora Press.

In the editor's Insert Shortcode picker these appear as **Lumora Gallery — Album**, **Lumora Gallery — Images by ID** and **Lumora Gallery — Newest Images**. Images by ID inserts `[lumora_gallery_album image_id=""]` with the ids left blank, ready for you to paste image ids between the quotes.

**Posts &rsaquo; Shortcodes** (the Lumora Gallery tab) in the admin has the full attribute reference and copy-paste examples for both shortcodes.

## Settings

Plugins &rsaquo; Lumora Gallery &rsaquo; Settings lists every configured Gallery connection, with Edit/Delete/"Make Default" actions and an "Add Connection" button — configure one per separately-installed Gallery site you want to embed from. Each connection needs:

- A label (shown in this list and in the Insert Shortcode picker's Gallery field) — its slug, used by a shortcode's own `gallery="..."` attribute, is derived from the label when the connection is first created and never changes afterward.
- The Gallery database's host, port, name, username, password, and table prefix.
- The Gallery site's public base URL — used to build "View album" links and thumbnail/full-image URLs, since this plugin has no access to the Gallery site's own PHP URL-building code.

One connection is always marked Default — whichever a shortcode resolves to when it omits `gallery` entirely. With only one connection configured, `gallery` never needs to be written at all.

If a Gallery install's own `config.php` is readable on this server's local filesystem, "Auto-detect from config.php" (on that connection's Add/Edit screen) pre-fills the database fields above straight from it (the same convenience the WordPress Importer plugin offers for a source site's `wp-config.php`) — and, once that connection actually works, the base URL too, read from the Gallery's own database. Every pre-filled field stays fully editable; this is a shortcut, not a requirement. If the Gallery site lives in a directory next to this Lumora Press install on the same server, "Discover config.php" finds it for you — clicking a discovered candidate runs Auto-detect on it in one click, no path to type at all.

"Save &amp; Test Connection" confirms the credentials can open a connection and see the Gallery's own tables, without exposing raw connection errors on the settings screen.

Left with no connection configured, both shortcodes simply render nothing — never a fatal error. A shortcode naming an unknown `gallery` slug (or a connection that gets deleted later) does the same.

## Deleting this plugin

Deactivating or updating the plugin never removes anything. Deleting it removes its files, and keeps its data unless you tick **Also delete this plugin's data** on the confirmation screen. That erases, permanently: its settings, including the saved gallery database connection details. Your gallery itself is not touched.
