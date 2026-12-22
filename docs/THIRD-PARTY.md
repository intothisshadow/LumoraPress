# Third-Party Assets

An inventory of every third-party asset Lumora Press bundles or references at runtime. Keep this updated whenever a third-party asset is added, removed, or its pinned version is changed as part of a release (LP-051).

Lumora Press deliberately vendors none of these locally. Each is loaded from jsDelivr at a version pinned in the code (never a floating `@latest`), and the Content-Security-Policy built in [`include/bootstrap.php`](../include/bootstrap.php) only allow-lists `cdn.jsdelivr.net` for `script-src`, `style-src`, and `font-src`, plus Google Fonts for `style-src` and `font-src` — no other third-party origin is reachable from a page. This keeps core's own PHP dependency-free while still avoiding an unreviewed floating version.

## TinyMCE

- **Purpose:** WYSIWYG (visual HTML) editor for posts and pages (LP-016).
- **Current version:** 7 (major-version pin only; jsDelivr resolves the latest 7.x release — see Notes).
- **Date added:** 2026-07-25 (v0.3.0 "Admin")
- **Date last updated:** 2026-07-25 (v0.3.0 "Admin")
- **Loaded from:** CDN (jsDelivr)
- **Source URL:** https://github.com/tinymce/tinymce
- **License:** GPL v2+ (self-hosted/community edition; no cloud API key)
- **Local installation path:** N/A — not bundled
- **Homepage/Documentation URL:** https://www.tiny.cloud/docs/tinymce/latest/
- **Notes:** Loaded by [`admin/assets/js/content-editor.js`](../admin/assets/js/content-editor.js) with `license_key: 'gpl'` to force the open-source self-hosted mode (no cloud nag/telemetry). The version pin is major-only (`tinymce@7`, unlike EasyMDE/PhotoSwipe's exact pins) — deliberately not tightened further; if this drifts to an exact patch pin in a future release, update this entry. The editor's toolbar includes a custom `lumoraMedia` button wired to Lumora Press's own Media Manager picker (no plugin from TinyMCE's ecosystem).

## EasyMDE

- **Purpose:** Markdown editor for posts and pages (LP-015).
- **Current version:** 2.18.0
- **Date added:** 2026-07-25 (v0.3.0 "Admin")
- **Date last updated:** 2026-07-25 (v0.3.0 "Admin")
- **Loaded from:** CDN (jsDelivr)
- **Source URL:** https://github.com/Ionaru/easy-markdown-editor
- **License:** MIT
- **Local installation path:** N/A — not bundled
- **Homepage/Documentation URL:** https://github.com/Ionaru/easy-markdown-editor#readme
- **Notes:** Loaded by [`admin/assets/js/content-editor.js`](../admin/assets/js/content-editor.js). Bundles its own copy of CodeMirror internally — Lumora Press does not load or pin CodeMirror separately (see the CodeMirror entry below). `autoDownloadFontAwesome` is explicitly disabled and Font Awesome 4 (see entry below) is loaded manually instead, so its icon fetch stays on the already CSP-allowed `cdn.jsdelivr.net` origin. Autosave is enabled (`localStorage`, 15s interval, keyed per-textarea) as a client-side safety net independent of the LP-017 server-side Revisions feature.

## PhotoSwipe

- **Purpose:** Lightbox/gallery viewer for images (LP-031), used both in the admin Media Manager and in the Lumora Classic theme's public-facing image galleries.
- **Current version:** 5.4.4
- **Date added:** 2026-07-25 (v0.3.0 "Admin")
- **Date last updated:** 2026-07-25 (v0.3.0 "Admin")
- **Loaded from:** CDN (jsDelivr)
- **Source URL:** https://github.com/dimsemenov/photoswipe
- **License:** MIT
- **Local installation path:** N/A — not bundled
- **Homepage/Documentation URL:** https://photoswipe.com/
- **Notes:** Loaded independently in two places with the same pinned version and a shared `.lp-pswp-caption` UI extension: [`admin/assets/js/media-viewer.js`](../admin/assets/js/media-viewer.js) (admin Media Manager preview) and [`assets/js/media-viewer.js`](../assets/js/media-viewer.js) (public-facing galleries, served via `core_asset_url()` from `FooterAssets::render()` so it's theme-independent, not vendored per theme) — deliberately separate copies so the admin does not depend on whichever theme happens to be active. The stylesheet (`photoswipe.css`) is loaded via `<link>` in both `admin/views/layout-footer.php` and `FooterAssets::render()`.

## CodeMirror

- **Purpose:** Syntax-highlighting code editor for the Theme File Editor (LP-050) — line numbers, code folding, bracket matching/auto-closing, find & replace, go-to-line, per-language modes (PHP, CSS, JavaScript, HTML, XML/SVG, Markdown, JSON).
- **Current version:** 5.65.16 (CodeMirror 5, not 6)
- **Date added:** 2026-08-01
- **Date last updated:** 2026-08-01
- **Loaded from:** CDN (jsDelivr)
- **Source URL:** https://github.com/codemirror/codemirror5
- **License:** MIT
- **Local installation path:** N/A — not bundled
- **Homepage/Documentation URL:** https://codemirror.net/5/
- **Notes:** Loaded directly (not transitively through EasyMDE) by [`admin/assets/js/theme-file-editor.js`](../admin/assets/js/theme-file-editor.js), which also separately loads a handful of CM5 mode/addon scripts (`mode/php`, `mode/css`, `mode/javascript`, `mode/xml`, `mode/htmlmixed`, `mode/markdown`, plus the `fold`/`search`/`dialog`/`edit` addons) from the same pinned version, in dependency order. CodeMirror 5 (UMD/global build, plain `<script>`/`<link>` tags) was chosen over CodeMirror 6 specifically to match this project's existing no-bundler, no-ES-module CDN-loading convention — see this file's earlier note (now superseded) that CodeMirror was only ever present transitively inside EasyMDE's own bundle; this is the "future feature" that note anticipated. The two copies are independent: EasyMDE still bundles its own internal CodeMirror 5 copy for the Markdown editor, and upgrading one does not affect the other.

## Font Awesome (editor toolbar, v4)

- **Purpose:** Icon glyphs for EasyMDE's default Markdown editor toolbar (bold, italic, lists, link, image, preview, fullscreen, and the custom "Insert from Media Manager" button).
- **Current version:** 4.7.0
- **Date added:** 2026-07-25 (v0.3.0 "Admin")
- **Date last updated:** 2026-07-25 (v0.3.0 "Admin")
- **Loaded from:** CDN (jsDelivr)
- **Source URL:** https://github.com/FortAwesome/Font-Awesome
- **License:** Font (SIL OFL 1.1) + CSS/icons (MIT)
- **Local installation path:** N/A — not bundled
- **Homepage/Documentation URL:** https://fontawesome.com/v4/
- **Notes:** Loaded explicitly by [`admin/assets/js/content-editor.js`](../admin/assets/js/content-editor.js) instead of via EasyMDE's own `autoDownloadFontAwesome` option, so the font request stays on the CSP-allow-listed `cdn.jsdelivr.net` origin rather than an arbitrary one EasyMDE would otherwise pick. Version 4 specifically (not a later major) because that is the icon set EasyMDE's own CSS references by class name (e.g. `fa fa-bold`). Independent of the front-end plugin below — this load is scoped to the post/page editor screen only.

## Font Awesome (Font Awesome plugin, v6 — front-end, optional)

- **Purpose:** Icon glyphs for the front-end `[icon]` shortcode and `lp_icon()` theme/plugin helper, provided by the bundled first-party `content/plugins/font-awesome` plugin.
- **Current version:** 6.5.2 (default; an administrator can pin a different Font Awesome Free release number in Settings &rsaquo; Appearance &rsaquo; Font Awesome).
- **Date added:** 2026-08-04
- **Date last updated:** 2026-08-04
- **Loaded from:** CDN (jsDelivr) by default; an administrator can switch to a self-hosted URL of their own instead — see the plugin's own README.md. Either way, nothing loads unless the plugin is both active and enabled in its own settings (off by default).
- **Source URL:** https://github.com/FortAwesome/Font-Awesome
- **License:** Font (SIL OFL 1.1) + CSS/icons (MIT)
- **Local installation path:** N/A — not bundled (self-hosted mode still points at a URL the administrator controls; this project doesn't vendor the files itself)
- **Homepage/Documentation URL:** https://fontawesome.com/
- **Notes:** A self-hosted delivery URL's origin is added to the Content-Security-Policy's `style-src`/`font-src` directives at runtime (`FontAwesomeService::filterCsp()`) — CDN delivery needs no CSP change, since `cdn.jsdelivr.net` is already allow-listed for the reasons documented throughout this file.

## Auto-Embed provider origins (iframes, no JS/CSS loaded)

- **Purpose:** LP-023's Auto-Embed feature (`app/Services/EmbedService.php`) turns a bare provider URL, alone on its own line in a post/page, into an `<iframe>` pointing at that provider's own embed endpoint. Unlike every other entry in this file, nothing is downloaded or executed from these origins by Lumora Press itself — the browser loads the iframe directly, the same as it would any `<img>`/`<a>` a visitor's browser follows. Listed here anyway because each origin is added to the Content-Security-Policy's `frame-src` directive at runtime (`EmbedService::filterCsp()`), the same "why is this origin reachable at all" question this file otherwise answers for CDN-loaded scripts/styles.
- **Origins (one per enabled provider, added only while Settings &rsaquo; Embeds' matching toggle is on):**
  - YouTube — `https://www.youtube.com`
  - Vimeo — `https://player.vimeo.com`
  - SoundCloud — `https://w.soundcloud.com`
  - Spotify — `https://open.spotify.com`
  - CodePen — `https://codepen.io`
- **Date added:** 2026-08-04

## Twitter/X Auto-Embed (`platform.twitter.com/widgets.js`)

- **Purpose:** LP-070's Twitter/X provider for the same Auto-Embed feature above — split out from it because, unlike the five iframe-only providers, Twitter/X has no plain-iframe embed. `EmbedService::wrap()` instead emits a `<blockquote class="twitter-tweet">` and `FooterAssets::render()` (called from every theme's `footer.php` via `do_action('footer_assets')`) conditionally loads `platform.twitter.com/widgets.js`, which scans the page on load and replaces each matching blockquote with its own rendered iframe. Unlike the iframe-only providers above, this one *does* download and execute a third-party script, so it gets its own entry rather than folding into the iframe-only list.
- **Current version:** N/A — Twitter/X does not publish a pinned/versioned build of `widgets.js`; it is always loaded from the unversioned `https://platform.twitter.com/widgets.js` URL Twitter/X itself documents for this purpose.
- **Date added:** 2026-08-06
- **Date last updated:** 2026-08-06
- **Loaded from:** `platform.twitter.com` directly (not jsDelivr — this is Twitter/X's own hosted script, not a package on npm/GitHub).
- **Source URL:** https://developer.x.com/en/docs/x-for-websites/javascript-api/guides/set-up-twitter-for-websites
- **License:** Proprietary (Twitter/X's own hosted script; not redistributed by Lumora Press).
- **Local installation path:** N/A — not bundled, and never will be; this is the one third-party asset in this file that Lumora Press does not control the version of at all.
- **Homepage/Documentation URL:** https://developer.x.com/en/docs/x-for-websites/javascript-api/guides/set-up-twitter-for-websites
- **Notes:** Loaded only when Settings &rsaquo; Embeds' Twitter/X toggle is on **and** the current page actually rendered a tweet embed (`ScriptEmbeds::isUsed('twitter')`, mirroring `MediaViewer`'s identical PhotoSwipe gating) — a page with no tweet links loads nothing extra. Widens the Content-Security-Policy's `script-src` and `frame-src` (for `platform.twitter.com`) and `connect-src` (for `syndication.twitter.com`, which `widgets.js` calls to fetch a tweet's content) — see `EmbedService::filterCsp()`.

## Bluesky Auto-Embed (`embed.bsky.app/static/embed.js`)

- **Purpose:** LP-071's Bluesky provider for the same Auto-Embed feature — the same script+blockquote shape as Twitter/X above (`EmbedService::wrap()` emits `<blockquote class="bluesky-embed">`, and `FooterAssets::render()` conditionally loads `embed.bsky.app/static/embed.js`, which scans the page and replaces each matching blockquote with its own rendered iframe), but with one further difference from every other provider in this file: Bluesky's blockquote needs a resolved AT-URI and content hash that cannot be derived from the pasted URL alone, so this is the one provider where Lumora Press itself makes an outbound request — once, at save time, via `BlueskyResolverService` (`app/Services/BlueskyResolverService.php`), never at render time. See that class's own docblock and `EmbedService`'s class docblock for the full reasoning.
- **Current version:** N/A — same as Twitter/X's `widgets.js` above, no pinned/versioned build exists; loaded from the unversioned `https://embed.bsky.app/static/embed.js` URL Bluesky's own docs specify.
- **Date added:** 2026-08-06
- **Date last updated:** 2026-08-06
- **Loaded from:** `embed.bsky.app` directly (not jsDelivr — Bluesky's own hosted script and oEmbed endpoint, not a package on npm/GitHub).
- **Source URL:** https://docs.bsky.app/docs/advanced-guides/oembed
- **License:** Proprietary (Bluesky's own hosted script/API; not redistributed by Lumora Press).
- **Local installation path:** N/A — not bundled, and never will be.
- **Homepage/Documentation URL:** https://docs.bsky.app/docs/advanced-guides/oembed
- **Notes:** The `embed.js` script tag is loaded only when Settings &rsaquo; Embeds' Bluesky toggle is on **and** the current page actually rendered a resolved Bluesky embed (`ScriptEmbeds::isUsed('bluesky')`, same gating shape as Twitter/X and PhotoSwipe above). Separately, the one-time `embed.bsky.app/oembed` resolution request only fires from the `post_saved`/`page_saved` hooks in `include/bootstrap.php`, and only while the Bluesky toggle is on — a disabled toggle means this app never contacts Bluesky's servers at all, matching every other provider's on/off behavior. Widens the Content-Security-Policy's `script-src` and `frame-src` for `embed.bsky.app` — see `EmbedService::filterCsp()`.

## Instagram Auto-Embed (`www.instagram.com/embed.js`)

- **Purpose:** LP-178's Instagram provider for the same Auto-Embed feature — the same script+blockquote shape as Twitter/X above (`EmbedService::wrap()` emits `<blockquote class="instagram-media" data-instgrm-permalink="...">`, and `FooterAssets::render()` conditionally loads `www.instagram.com/embed.js`, which scans the page and replaces each matching blockquote with its own rendered iframe). Covers both a regular post (`/p/{shortcode}`) and a Reel (`/reel/{shortcode}`) — both are permalink-addressable and share the same embed shape. Unlike Bluesky, needs no save-time resolution: the pasted URL alone is enough, and Instagram's own script does its own client-side fetch, so this stays exactly as network-request-free (from Lumora Press's own server) as Twitter/X already is.
- **Current version:** N/A — same as Twitter/X's `widgets.js` above, no pinned/versioned build exists; loaded from the unversioned `https://www.instagram.com/embed.js` URL Instagram's own documentation specifies.
- **Date added:** 2026-09-17.
- **Date last updated:** 2026-09-17.
- **Loaded from:** `www.instagram.com` directly (not jsDelivr — Instagram's own hosted script, not a package on npm/GitHub).
- **Source URL:** https://developers.facebook.com/docs/instagram-platform/oembed
- **License:** Proprietary (Instagram's own hosted script/API; not redistributed by Lumora Press).
- **Local installation path:** N/A — not bundled, and never will be.
- **Homepage/Documentation URL:** https://developers.facebook.com/docs/instagram-platform/oembed
- **Notes:** The `embed.js` script tag is loaded only when Settings &rsaquo; Embeds' Instagram toggle is on **and** the current page actually rendered an Instagram embed (`ScriptEmbeds::isUsed('instagram')`, same gating shape as Twitter/X and Bluesky above). Widens the Content-Security-Policy's `script-src`, `frame-src`, and `connect-src` for `www.instagram.com` — see `EmbedService::filterCsp()`.

## Tumblr API (Crossposter plugin)

- **Service:** `https://api.tumblr.com/v2` and `https://www.tumblr.com/oauth2/authorize`. No library or script is bundled.
- **When it is contacted:** only while an administrator connects an account and when someone presses a crosspost button. Visitors' browsers never contact it.
- **What is sent:** the application's consumer key and secret, the account's access tokens, and for each crosspost the post's title, content or excerpt, tags and address. Tumblr fetches the post's images from your site by their URLs.

## CSS frameworks

None. The admin UI and every bundled theme (`content/themes/*/style.css`) are hand-written CSS with no third-party framework (Bootstrap, Tailwind, etc.) at any layer, per the project's "lightweight, understandable" goal.

## Bundled PHP libraries

None. Lumora Press has no `composer.json`/`vendor/` runtime dependency (`vendor/` exists only as an empty placeholder with a `.htaccess` deny rule) — all application code is first-party. The `PHP Test Suite/` has its own, separate `composer.json` for PHPUnit/PHPStan, but those are dev/test-only tooling, not something the running application ships or depends on.

## Bundled icon libraries

None beyond Font Awesome above (editor-toolbar-only, CDN-loaded). No icon font or SVG icon set is bundled locally or used in the public-facing themes or the rest of the admin UI.

## Fonts

Lumora Classic bundles its two fonts. The admin UI and every other theme rely on the visitor's/admin's system font stack unless a site owner adds a Google Fonts URL under Appearance › Theme Options › Typography.

### Lora and Playfair Display (Lumora Classic)

- **Purpose:** Body text (Lora) and titles/headings (Playfair Display) in the bundled Lumora Classic theme.
- **Loaded from:** The theme itself, so visitors' browsers contact no font host for them.
- **License:** SIL Open Font License 1.1 (license texts are in `assets/fonts/OFL-Lora.txt` and `assets/fonts/OFL-PlayfairDisplay.txt`)
- **Local installation path:** `content/themes/lumora-classic/assets/fonts/` (woff2 files for the Latin and Latin Extended subsets), declared in `content/themes/lumora-classic/fonts.css`
- **Notes:** Both are variable fonts (Lora 400–700 in regular and italic, Playfair Display 500–800), taken from Google Fonts. `header.php` preloads the main body file and links `fonts.css`, unless Theme Options › Lumora Classic › "Use the theme's Lora and Playfair Display fonts" is switched off; the theme then falls back to Georgia.

## Any future JavaScript libraries

None currently planned beyond the four above. Add a new entry to this file in the same release that introduces one, following the format used here.

A cropping library (e.g. Cropper.js) was deliberately **not** added for LP-040's manual featured-image cropping — a single drag/move/resize rectangle over one `<img>` is straightforward plain-DOM/mouse-event code (`admin/assets/js/featured-image-crop.js`), so it didn't clear the bar for a new CDN dependency the way EasyMDE/TinyMCE/CodeMirror's much larger surface area did. The Media Manager's image editor (`admin/assets/js/image-editor.js`) later added rotation, flipping, aspect-ratio locking, and touch support on top of the same approach (a canvas preview plus pointer events), and still didn't need a library. Revisit this note if a future ticket needs something that code can't reasonably cover, such as free-angle rotation or pinch-zoom.
