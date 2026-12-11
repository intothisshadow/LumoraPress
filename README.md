# Lumora Press

Lumora Press is a lightweight, self-hosted PHP blogging platform inspired by the elegance and simplicity of classic WordPress. It focuses on writing, publishing, and customization through traditional themes, widgets, and plugins—without block editors, page builders, AI features, or unnecessary complexity. Designed for personal websites, fansites, and hobbyists, Lumora Press aims to be fast, stable, familiar, and enjoyable to use on modern PHP while remaining friendly to shared hosting environments.

> Sit down. Write. Publish.

**Current release**: 1.6.0

## Who is Lumora Press for?

Lumora Press is made for people who want to run their own website without turning website management into a full-time job.

It is particularly suited to:

- Personal websites and blogs
- Fansites and fan communities
- Hobby and interest sites
- Small community websites
- Developers who enjoy building traditional PHP themes and plugins

If you like the simplicity of classic WordPress but want a smaller, independent, self-hosted platform, Lumora Press is built for you.

## Features

### Compatibility

Lumora Press is inspired by the philosophy and workflow of classic WordPress, particularly its pre-block-editor era — traditional PHP theme templates and a familiar `add_action()`/`do_action()`/`add_filter()`/`apply_filters()` hook API.

Lumora Press is an independent, from-scratch codebase, not a WordPress fork or compatibility layer. **Actual WordPress themes and plugins will not work unmodified.** WordPress themes depend on WordPress-specific template tags and globals such as `wp_head()`, `get_header()`, and `$wp_query`; plugins commonly depend on APIs such as `WP_Query`, `wpdb`, and `wp_enqueue_script()`, which Lumora Press does not implement.

Developers familiar with classic WordPress will find the overall structure familiar, but existing WordPress themes and plugins must be adapted to Lumora Press's own APIs. See [Themes & Plugins](#themes--plugins) below.

### Publishing
- Posts and Pages, with hierarchical page URLs
- Drafts, scheduling, revisions, previews, and trash
- Categories and tags, with hierarchical category URLs, archive pages, merge, and bulk actions
- Sticky and private posts
- Configurable permalink structure (post name, date-based, or custom), with optional automatic redirects from the old URLs when it changes
- Threaded comments and moderation
- Email subscriptions to a post's or page's comments (with confirmation and unsubscribe links) and in-app notifications for signed-in users (replies, posts awaiting review, new versions, failing email, and more, each with a button to the page that handles it and a per-person mute)
- Optional comment likes or emoji reactions, visitor reporting of comments, quoting, @mentions, role badges, and an "(edited)" marker
- RSS, Atom, and JSON Feed (site-wide, per-category, per-tag, per-author, Pages, and comments)
- Optional user registration, off by default and built to resist spam: accounts exist only after the emailed link is confirmed, with per-IP limits, a flood pause, disposable-email blocking, refusal of reserved names such as "support", optional administrator approval, and a hold on new accounts' first comments (Settings &rsaquo; Registration)
- Performance settings: deferred scripts, Google Fonts hosted on your own site, reverse-proxy and CDN support, WebP thumbnails, and speed checks with recommendations (Settings &rsaquo; Performance)
- Relevance-ranked search across posts, pages, categories, tags, and authors, with "exact phrase" and -word searches, filters (content type, category, tag, author, date range), sorting, results that update in place, title suggestions or live results as you type, recent and popular searches, "Did you mean?" spelling corrections, optional partial and fuzzy matching, and search statistics; content types, categories, and pages can be left out of search, posts can rank higher when their tags or categories match, repeated searches are answered from briefly saved results, and a Search Index panel checks the search indexes and rebuilds them, by hand or on a schedule (Settings &rsaquo; Search)

### Media
- Media library with virtual folders and metadata
- Media Manager folder tools: pin the folders you use most to a "Pinned" group at the top of the sidebar, drag files (or a whole selection) from the Thumbnails or List view onto a folder to move them, and type in "Jump to folder" to find a folder by its full path, with your most recent folders listed when the box is empty
- Featured images with manual cropping
- Image editing: crop (with aspect-ratio presets), rotate, and flip, saved as a new copy or over the original, from the Media Manager or from a dialog wherever an image is chosen (the editors' Insert Image and Edit Image dialogs, featured images, category images)
- Multi-file uploads with per-file progress
- FTP media import
- Insert several images or files in one go: "Select Several" in the Insert Image window (click or Shift-click, inserted in the order selected) and checkboxes in the Insert File window, with an option to insert the selected images as one gallery
- Image captions, added while inserting an image in either editor and shown under the image, in the lightbox, and under featured images
- Image lightbox viewer
- Audio and video player, embeddable in post/page content
- Download statistics for documents, archives, audio, and video

### Appearance
- Classic PHP themes (header.php, single.php, etc.)
- Theme browser with live, whole-site preview
- Theme Options / Customize screen — no CSS editing required
- Custom CSS
- Widgets (including an Image widget) and navigation menus, with nested submenus and menu items you can hide without deleting them
- Built-in theme file editor
- Public light/dark mode toggle

### Administration
- User and role management
- Maintenance mode
- Automatic, downloadable backups and one-click rollback
- Updates via GitHub Releases or a manual ZIP upload
- Portable settings export/import between installs
- Full content export, as a Lumora Press file for moving to another Lumora Press site or as a WordPress (WXR) file for moving elsewhere, plus import of Lumora Press exports

### SEO & Privacy
- SEO titles and meta descriptions
- Canonical URLs
- XML sitemap and JSON-LD structured data
- Admin-managed URL redirects
- Configurable `robots.txt`/`noindex`
- Optional, off-by-default anonymous install ping (see [Privacy](#privacy-anonymous-install-ping))
- Optional comment IP address anonymization, a configurable guest Website field, and GDPR-style comment data export/erasure by commenter email (Settings &rsaquo; Privacy)

For the complete feature list and implementation details, see [`docs/FEATURES.md`](docs/FEATURES.md).

## Requirements

| Requirement | Needed | Notes |
| --- | --- | --- |
| PHP | 8.3, 8.4, 8.5, or 8.6 (8.5 recommended) | PHP 8.2 is no longer tested or supported. Lumora Press does not yet refuse to run on it, but it reaches the end of its security support on 31 December 2026, so upgrade to 8.3 or later. |
| Database | MySQL 5.6.4+ or MariaDB 10.0.5+ (MySQL 8.4+ or MariaDB 10.11+ recommended) | The oldest versions with InnoDB `FULLTEXT` index support, which search uses. Lumora Press is tested on MySQL 5.6, 5.7, 8.0, 8.4, and 9.7, and on MariaDB 10.0, 10.4, 10.11, 11.4, and 11.8, and should install and run on all of them. Only database versions that their vendor still maintains are actively supported, though. If you have a problem on a version that has reached end of life, the advice will be to move to a currently supported release. Check the MySQL and MariaDB websites for which versions those are. |
| PHP extensions | `pdo`, `pdo_mysql`, `session`, `json`, `zip` | `zip` is required only for the manual core-update, theme-install, and Lumora Press content export/import features. |
| Web server | Apache with `mod_rewrite` | The shipped `.htaccess` files assume Apache. |
| Writable folders | `config/`, `storage/logs/`, `storage/sessions/`, `storage/cache/`, `content/uploads/` | Must be writable by the web server user. |

The installer checks all of the above before doing anything else and shows a clear, specific message if something is missing.

## Installation

1. Upload or extract every file, including `.htaccess` in the same folder as `index.php`. Files whose names start with a dot are hidden by default in many file managers and FTP clients, so turn on "show hidden files" first. Without it the front page loads but the admin area doesn't.
2. Point your web server's document root at this directory (`LumoraPress/`), or at a subdirectory of it if you're hosting Lumora Press alongside other sites (e.g. `https://example.com/blog/`) — both are supported, and the installer detects which one it's running under automatically.
3. Visit the site in a browser. If no configuration exists yet, you will be redirected to the installer automatically.
4. Follow the two-step installer: database connection details, then site name, timezone, language, and the administrator account.
5. The `install/` directory is removed automatically once installation succeeds (permissions allowing — if it can't be removed, the success page tells you to delete it by hand, and the admin Dashboard keeps showing a reminder until it's gone — including if a manual update ever restores it).
6. Log in at `/admin/` (or `/blog/admin/` etc. for a subdirectory install).

Want to keep a "coming soon" page up at the site's URL while you install and configure things? Drop a static `index.html` in the same directory as `index.php` before you start — it takes over the site root instead of the app (or the installer) for as long as it's there. Delete it whenever you're ready to go live; every other URL, including the installer and `/admin/`, is unaffected the whole time.

## Updating

Administrators can update Lumora Press entirely from within the admin panel — no FTP or SSH required — under **Maintenance &rsaquo; Updates**. You can either check GitHub Releases directly or upload an official release ZIP by hand.

- The update package is validated before anything is touched.
- Core files and the database are backed up automatically first.
- Any database migrations the new version needs run automatically.
- Your uploads, your own themes/plugins, and your configuration are never overwritten.
- A bundled plugin or theme you have deleted stays deleted: an update only puts back the ones still on your site. A plugin or theme that is new in a release is still added. The **Plugins** and **Appearance** &rsaquo; **Themes** screens list what you removed, with a **Restore** button, and the update result names anything it left out.
- If anything goes wrong mid-update, Lumora Press rolls back to the pre-update backup automatically.
- If an update is interrupted partway (the browser tab was closed or the connection dropped), Maintenance &rsaquo; Updates says so and offers to **Resume** it or **Discard** it; discarding restores the backup taken at the start if any new files were already in place. No other update can be started until you choose one.
- If the admin panel itself ever becomes unreachable after a failed update, the backup files can also be restored by hand.

The plugins bundled with Lumora Press can also be updated on their own, without updating Lumora Press itself. When a release includes a newer version of one, the **Plugins** screen marks it "Update available" with an **Update** button (use **Check for Updates** there, or on Maintenance &rsaquo; Updates, to look for new releases). The same backup, checks, and automatic rollback apply, but only that plugin's folder is replaced. If the new plugin version needs a newer Lumora Press than you're running, it's refused until you update Lumora Press first.

Any plugin can also be updated from a ZIP you have: open the plugin's **Details** on the **Plugins** screen and use **Update from ZIP**. The ZIP must be for that same plugin. A review screen shows the installed and uploaded versions (with a warning if the ZIP is the same version or older) before anything changes. The plugin's files are swapped in one step and the previous files are put back if it fails, and whether the plugin is active and its settings are kept.

The same applies to the theme bundled with Lumora Press (Lumora Classic): **Appearance** &rsaquo; **Themes** shows an "Update available" badge and an **Update** button when a release includes a newer version of it, with a **Check for Updates** button there too. Only that theme's folder is replaced, and your Theme Options are kept. A theme version that needs a newer Lumora Press (or PHP) than you're running is refused. Themes you installed yourself are never touched; update those with a new ZIP as before.

Update history, backup management, and full mechanics are documented in [`docs/UPDATES.md`](docs/UPDATES.md).

## Moving Your Content

**Maintenance &rsaquo; Export** downloads your site's content — posts, pages, comments, media, users, menus, and widgets, or just the ones you pick — as a single file. Themes, plugins, site settings, and passwords are never included (use Export Settings on Maintenance &rsaquo; Tools to copy settings between Lumora Press sites). Data kept by plugins isn't included either: Downloads and Link Directory each have their own Export / Import screen.

- **Lumora Press (.zip)** keeps everything exactly as it is, for moving to another Lumora Press site or keeping as a backup. By default it also contains your uploaded images and files; uncheck "Include uploaded files" for a much smaller file that still lists every media item's details. Import it on the other site from **Maintenance &rsaquo; Import**, either by uploading it or — for an export too large for your host's upload limit, which one with uploaded files usually is — by copying it onto the server (FTP, SFTP, or your host's file manager) and entering its location; **Discover Export Files** lists any exports it finds next to your installation. If building an export that includes every uploaded file is too much for your host, export without them instead, copy the old site's `content/uploads` folder to the new server, and enter that folder when importing — each media file is read from it (**Discover Uploads Folders** finds other sites' uploads folders next to your installation). Importing the same site's export again updates what it brought in last time (or leaves it alone, if you choose) instead of creating duplicates. Imported users keep their roles but have no password yet — each one uses "Forgot password?" on the login screen before signing in.
- **WordPress WXR (.xml)** is WordPress's own export format, readable by WordPress and many other platforms. A few Lumora Press-only details (such as SEO overrides, featured-image crops, media folders, user roles, and widgets) have nowhere to go in that format; after the export you'll see a list of exactly what was left out. Like WordPress's own exports, it links to your uploaded files by address rather than containing them, so keep this site online until the importing site has fetched them. WordPress's importer downloads every file in a single request, so on a site with thousands of media files it can outlast the web server's time limit and stop partway; if that happens, raise the limit on the importing server (or ask your host to) and import again into a fresh site.

An export file holds your users' email addresses and all of your unpublished content, so treat it like a backup. It can be downloaded once, and is removed from the server right after (or after an hour if it's never downloaded).

## Privacy: Anonymous Install Ping

Lumora Press includes an opt-in, off-by-default mechanism to anonymously count active installs. This provides the developer with a rough, privacy-respecting understanding of real-world adoption, including which PHP versions are still in active use — useful for deciding when support for an older PHP version can be safely phased out.

- **Off by default.** Nothing is ever sent unless you explicitly enable **Anonymous install ping** in Settings &rsaquo; Privacy.
- **What is sent, and nothing else:**
  - A randomly generated install ID, created the first time the feature is enabled. It has no relationship to your domain, content, admin account, or any other data — there is no way to trace it back to your specific site from the ping alone. Each site address gets its own ID: if you restore a backup or copy the install to a different address, it gets a new ID there instead of being counted as the original site. A hash of the address stays on your server and is never sent.
  - Your installed Lumora Press version.
  - Your PHP version.
- **What is never sent:** your domain or site title, admin email, post/page/comment content, visitor data, or anything else.
- **Cadence.** The ping fires once immediately when you enable the feature, then at most roughly once a month afterward. It never fires on every page load. A "Send a test ping now" button on the Settings &rsaquo; Privacy screen lets you confirm it's working without waiting a month.
- **Independence from the update checker.** This uses a completely separate request from the GitHub release-check described above — enabling or disabling one never affects the other.

## Cookies

Lumora Press sets a small, fixed set of cookies — useful reference for writing your own site's privacy/cookie policy.

- **Session cookie** (`lumora_press_session`). Strictly necessary: it keeps a signed-in user logged in, and for every visitor, signed in or not, it carries the security tokens that protect forms such as the comment form against forgery. Set on every visit, marked HttpOnly and SameSite=Lax, and deleted when the browser closes. It holds only a random identifier. With more than one header image set, the server also remembers in the session which header image that visitor was last shown (so the next one can follow it); no extra cookie is involved.
- **Remember-me cookie**, set only when a user checks "Remember Me" on the login screen. Strictly necessary for the feature the user explicitly opted into; never set otherwise.
- **`lp_commenter_name` / `lp_commenter_email` / `lp_commenter_url`** — optional convenience cookies that pre-fill a guest's name/email/website on their next comment. Off by default site-wide (Settings &rsaquo; Discussion &rsaquo; "Enable comment cookies consent"), and even when the site owner turns that on, an individual guest still has to check "Save my name/email in this browser for next time" on the comment form itself before any of the three is ever set — no guest gets these cookies without their own explicit, per-comment opt-in.
- **`lp_voter`** — set only when a visitor who isn't signed in reacts to or reports a comment (both off by default, Settings &rsaquo; Discussion &rsaquo; Reactions &amp; Reporting). It holds a random identifier so the same browser can't react to or report one comment more than once; only a one-way hash of it is stored on the server, and it contains nothing about the visitor. Lasts one year.

Nothing else in Lumora Press core sets a cookie. A theme or plugin you install may set its own — check its own documentation.

## Themes & Plugins

If a plugin or theme breaks, the site keeps running where it can: a plugin that fails while loading is skipped, and a broken theme is replaced by Lumora Classic. When an error can't be skipped, you're emailed a recovery link that lets you sign in with the failing part paused and deactivate or fix it. Activating a plugin or theme that causes a fatal error is refused. See [Troubleshooting](docs/TROUBLESHOOTING.md) for details.

Themes are built from familiar, traditional PHP template files (`header.php`, `footer.php`, `single.php`, `page.php`, `archive.php`, `functions.php`, and friends) — no block editor, no `theme.json`, no Full Site Editing. Plugins use a classic hook API (`add_action()`/`do_action()`/`add_filter()`/`apply_filters()`).

### Bundled plugins

These ship with Lumora Press and are managed on the **Plugins** screen. Each has its own `README.md` in `content/plugins/`.

| Plugin | What it does |
| --- | --- |
| Contact Forms | Build simple contact forms, embed them with a shortcode, and read submissions in an admin inbox. |
| Downloads | Manage downloadable files and links by category, import them from GitHub, move them to another site with Export / Import, and show them anywhere with shortcodes. |
| Dummy Content | A developer utility that generates placeholder users, posts, pages, media, and comments, removable in one click. |
| Emoji Picker | A fast, fully offline emoji picker for the editor toolbar. |
| Font Awesome | Font Awesome icons for themes and plugins, from a CDN or self-hosted, with an `[icon]` shortcode. |
| Crossposter | Send a published post to Tumblr from the post editor, only when you choose to. |
| Link Directory | An organized directory of links to other sites, shown with a shortcode or a Links widget. |
| Lumora Gallery Shortcodes | Embed albums and images from separately installed Lumora Gallery sites into posts and pages (optional). |
| Lumora Shield | Extra hardening and spam prevention for comments, contact forms, sign-ups, and author archives. |
| Lumora Sweep | Preview-before-delete database cleanup for old revisions, trash, spam, and never-used sign-up accounts. |
| Site Analytics | Add Plausible, Fathom, Matomo, or Google Analytics 4 by choosing a provider and entering its ID. |
| Visitor Stats | A local, cookie-free page-view counter with Dashboard and Stats screens. |
| WordPress Importer | Move an existing WordPress site's users, posts, pages, media, and comments into Lumora Press. |

Deleting a plugin removes its files and keeps its data. On the confirmation screen you can also choose to erase that data, which can't be undone; where there is something worth keeping, the screen tells you how to back it up first. Deactivating or updating a plugin never removes data, and content such as posts and Media Library files always stays.

Some plugins need another plugin to work; their Details list it under Dependencies. Such a plugin can be activated only once the plugins it needs are installed and active, and a plugin that an active plugin depends on can't be deactivated until that plugin is deactivated first. Selecting both and using a bulk action handles the order for you.

### Building themes and plugins

- Building a theme: [`docs/THEME-DEVELOPMENT.md`](docs/THEME-DEVELOPMENT.md)
- Building a plugin, or the hook/filter reference: [`docs/DEVELOPER-APIS.md`](docs/DEVELOPER-APIS.md)

## Documentation

- [`docs/FEATURES.md`](docs/FEATURES.md) — full feature inventory
- [`docs/SHORTCODES.md`](docs/SHORTCODES.md) — every `[shortcode]` tag you can type into a post, page, or Download, with its full attribute reference
- [`docs/SPAM-PROTECTION.md`](docs/SPAM-PROTECTION.md) — how comments and logins are protected, handling spam, and what is recorded
- [`docs/MIGRATING-FROM-WORDPRESS.md`](docs/MIGRATING-FROM-WORDPRESS.md) — step-by-step tutorial for moving a WordPress site into Lumora Press
- [`docs/CLOUDFLARE.md`](docs/CLOUDFLARE.md) — setting up your site behind Cloudflare
- [`docs/UPDATES.md`](docs/UPDATES.md) — update system mechanics
- [`docs/THEME-DEVELOPMENT.md`](docs/THEME-DEVELOPMENT.md) — theme author reference
- [`docs/DEVELOPER-APIS.md`](docs/DEVELOPER-APIS.md) — hooks, filters, and plugin reference
- [`docs/ARCHITECTURE.md`](docs/ARCHITECTURE.md) — codebase structure and core services, for contributors
- [`docs/TROUBLESHOOTING.md`](docs/TROUBLESHOOTING.md) — common problems and fixes
- [`docs/CHANGELOG.md`](docs/CHANGELOG.md) / [`docs/HISTORY.md`](docs/HISTORY.md) — release history
