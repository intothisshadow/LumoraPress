# History

Completed work is moved here from `TODO.md` at release time.

---

Releases 1.0.0 and later are below. Earlier releases are archived one file per release in [`history/`](history/):

- [0.1.0](history/0.1.0.md) (2026-07-21)
- [0.3.0](history/0.3.0.md) (2026-07-25)
- [0.4.0](history/0.4.0.md) (2026-08-01)
- [0.5.0](history/0.5.0.md) (2026-08-04)
- [0.6.0](history/0.6.0.md) (2026-08-10)
- [0.7.0](history/0.7.0.md) (2026-08-26)
- [0.8.0](history/0.8.0.md) (2026-08-28)
- [0.9.0](history/0.9.0.md) (2026-08-31)
- [0.10.0](history/0.10.0.md) (2026-09-04)
- [0.11.0](history/0.11.0.md) (2026-09-07)
- [0.12.0](history/0.12.0.md) (2026-09-09)
- [0.13.0](history/0.13.0.md) (2026-09-11)
- [0.14.0](history/0.14.0.md) (2026-09-13)
- [0.15.0](history/0.15.0.md) (2026-09-14)
- [0.16.0](history/0.16.0.md) (2026-09-16)
- [0.17.0](history/0.17.0.md) (2026-09-19)
- [0.18.0](history/0.18.0.md) (2026-09-25)
- [0.19.0](history/0.19.0.md) (2026-09-28)
- [0.20.0](history/0.20.0.md) (2026-10-01)
- [0.21.0](history/0.21.0.md) (2026-10-07)
- [0.22.0](history/0.22.0.md) (2026-10-08)
- [0.23.0](history/0.23.0.md) (2026-10-12)
- [0.24.0](history/0.24.0.md) (2026-10-14)
- [0.25.0](history/0.25.0.md) (2026-10-28)

---

## 1.0.0 (2026-10-30)

### LP-192. Pinned Media Folders

**Status:** Complete

Builds on LP-191's sidebar. Each user can pin folders they use often, and pinned folders appear in a "Pinned" group at the top of the sidebar, above the full tree. That way a folder three levels down (e.g. `Lucy Lawless`, `Icons`) is one click away without expanding branches. Mockup D from the 2026-10-02 brainstorm.

- [x] Store each user's pinned folders the same way collapsed folders are stored now (`UserService::getCollapsedMediaFolders()`/`setCollapsedMediaFolders()`): add matching get/set methods for pinned folder IDs, and drop IDs for folders that no longer exist when reading them.
- [x] Add "Pin to top" / "Unpin" to LP-191's per-folder actions menu, as a CSRF-protected POST that also works without JavaScript.
- [x] Render a "Pinned" group above the tree, in the user's pinned order, with the same row style and live counts. Hide the group entirely when nothing is pinned.
- [x] Mark a pinned folder in the main tree as well (a subtle pin icon), so it's clear why it appears twice.
- [x] Tests for the UserService get/set methods (including pruning deleted folder IDs) and for the pin/unpin handler's CSRF and permission checks.
- [x] Browser-verify pin/unpin, that pins persist across sessions, and that they're kept separately per user.


### LP-193. Drag Media Files Onto Folders

**Status:** Complete

At the moment you can only drag folders onto other folders (`folder-drag-drop.js`). To move files you have to select them and pick a destination from the "Move selected to…" bulk-action dropdown. This ticket lets you drag one or more selected files, in Thumbnails or List view, straight onto a folder in the sidebar (including LP-192's Pinned group) to move them there. The bulk-action dropdown stays as the keyboard-accessible fallback, the same way widget ordering kept Move Up/Move Down next to drag-and-drop.

- [x] Make media items draggable in both the Thumbnails and List layouts. Dragging an item that's part of a checked selection moves the whole selection; dragging an unchecked item moves just that item.
- [x] Highlight sidebar folder rows, "General uploads" (unassigned), and pinned rows as drop targets while dragging. Keep these clearly separate from the existing folder-reparenting drops, so dragging a file never reparents a folder and dragging a folder never moves files.
- [x] Submit the drop through the existing bulk-move handler (`target_folder` + selected IDs + CSRF) rather than a new endpoint, then show the result with the usual flash message. A full page reload is acceptable, since the counts change.
- [x] Show a drag preview with the number of files being moved ("Moving 12 files").
- [x] Keep it native HTML5 drag-and-drop with no library, following `folder-drag-drop.js`/`sortable.js`.
- [x] Tests: the bulk-move handler moving multiple IDs to a folder and to General uploads, rejecting invalid folder IDs, and rejecting bad CSRF tokens.
- [x] Browser-verify single-file and multi-select drops in both layouts, drops onto pinned folders, and that folder reparenting still works.


### LP-194. Jump-to-Folder Search

**Status:** Complete

With 30+ nested folders, finding one by scrolling the tree is slow, and the existing "Search folders" form (`folder_q`) needs a full page round trip. This ticket adds an instant "Jump to folder" filter in the sidebar header (mockup C's search behavior from the 2026-10-02 brainstorm, without moving the folders into a toolbar popover). Typing filters the already-rendered tree on the client. Each match shows its full path (`Star Trek DSC › 3.05 Die Trying`), and recently visited folders are listed when the box is empty and focused.

- [x] Add a filter input at the top of the sidebar that hides non-matching folder rows as you type. Ancestors of a match stay visible, and collapsed branches containing a match are expanded temporarily without changing the saved collapse state.
- [x] Show the full path for matches (from data already in the markup, e.g. a `data-folder-path` attribute rendered server-side), so identically named subfolders such as the several `Game of Thrones` folders can be told apart.
- [x] Keyboard support: Arrow keys move through the matches, Enter opens the highlighted folder, and Escape clears the filter.
- [x] Recent folders: the last ~5 folders visited, stored in `localStorage` (wrapped in try/catch, since it's only a per-browser convenience), shown when the input is focused and empty.
- [x] Keep the server-side `folder_q` search as the no-JavaScript fallback. Once the client-side filter works, decide whether its visible form should be hidden when JavaScript is available.
- [x] Browser-verify against the real library: partial matches, duplicate names told apart by their path, keyboard navigation, and that the saved collapse state isn't changed by filtering.


### LP-230. Move Editor Settings from General to Writing

**Status:** Complete

The "Editor" panel (default editor, lock-to-default) currently sits at the bottom of Settings › General (`admin/views/settings/general.php`, `form=editor_settings`), but it is a writing preference, not a site-identity one. Move it to Settings › Writing (`admin/views/settings/writing.php`), next to the other authoring options such as the Emoji Picker panel. Behavior doesn't change; only where the panel lives and the URL it posts to.

- [x] Move the `editor_settings` POST handler and the "Editor" panel (with its `<h2>` header bar) from `general.php` to `writing.php`, posting to `settings/writing`, and remove both from `general.php`.
- [x] Keep the existing `editor_settings` CSRF action and the `EditorPreferences::saveSiteSettings()` call unchanged; confirm the capability check on Writing matches what General required for this form.
- [x] Update every link or message that points at the old location (the hint text on My Profile and anywhere else that mentions Settings › General for the editor), and give any old bookmarked `settings/general#editor` anchor a sensible landing.
- [x] Update `README.md`, `docs/CHANGELOG.md`, and any other doc that describes the Editor setting as living under General.
- [x] Tests: update any existing test that posts `editor_settings` to `settings/general`, and add one that the Writing page saves the default editor and lock, rejects a bad CSRF token, and that General no longer handles the form.
- [x] Browser-verify on Settings › Writing: saving the default editor, saving the lock, and the My Profile preference being disabled while locked. Confirm General no longer shows the panel.


### LP-231. Admin Sidebar Mode as a Profile Preference

**Status:** Complete

The choice between the collapsed icon sidebar (with flyout submenus) and the classic full-width sidebar is currently remembered only per browser, in `localStorage` (`lpAdminSidebarMode`, `admin/assets/js/sidebar-mode.js`). Someone who uses several browsers or devices has to set it again on each one. Add a "Sidebar" option on My Profile that saves the choice on the account, so it follows the user everywhere. The toggle button in the sidebar stays as the quick way to switch.

- [x] Add a per-user sidebar mode setting (Collapsed / Full width), stored on the account the same way other profile preferences are (see how `ThemePreference` and the editor preference are stored), with a migration if a new column is needed. A user who has never chosen keeps today's default (collapsed).
- [x] Add a "Sidebar" field to My Profile (`admin/views/profile.php`) with a hint explaining it applies on every device, saved through the existing CSRF-protected profile form.
- [x] Render the saved mode server-side on `<html>` (the `lp-admin-sidebar-expanded` class) in the admin layout header, so the page doesn't flash the wrong layout before JavaScript runs.
- [x] Make the sidebar toggle button save the new mode to the account (a small CSRF-protected fetch POST, or a form fallback), keeping `localStorage` only as a fallback for when that save fails. Decide and document which wins if the two disagree (the account should).
- [x] Update the toggle button's `aria-pressed`/label to start from the server-rendered state.
- [x] Update `README.md`/`CHANGELOG.md` where the sidebar toggle is described.
- [x] Tests: the profile handler saves and validates the value (rejecting anything but the two modes) and rejects a bad CSRF token, and the layout header renders the class for each saved mode.
- [x] Browser-verify: changing it on My Profile, using the toggle button, persistence across a logout/login, and no layout flash on load.


### LP-232. Media Folder Counts Show Only a Folder's Own Files

**Status:** Complete

Each folder's count badge in the Media Manager sidebar adds up the files in all of its subfolders (the roll-up from the original file-count badges), so a file sorted into a subfolder still counts in every parent. That doesn't match what opening the folder shows, which is only the files filed directly in it. Show each folder's own count instead, so sorting files into subfolders makes the parent's number go down. "All Files" still shows the whole library and "General Uploads" its own count.

- [x] Show each folder's direct file count in the sidebar tree and the Pinned group, with no roll-up from subfolders.
- [x] Remove the now-unused roll-up method and its tests, and correct the comments that describe it.
- [x] Tests: the sidebar reads direct counts only (a parent with all its files moved into subfolders shows its own count), and the roll-up is gone.
- [x] Browser-verify against the real library: a parent folder's badge equals the number of files its own page lists.


### LPP-014. Visitor & Post View Statistics

**Status:** Complete

**2026-08-28:** populated from `TODO.md`'s LP-077 ("Visitor & Post View
Statistics"). That ticket was originally scoped as a core Dashboard
feature; once amended (same session) to add geo/referrer/browser/device
breakdowns, Ariane decided the whole thing belongs as an optional plugin
instead, so a webmaster who doesn't want any view tracking at all — not
even the basic per-post counter — never has it installed in the first
place, rather than needing to toggle it off. See `DECISIONS.md`. Nothing
below has been built yet; checklist items are carried over unchanged
from LP-077 except where noted.

#### Philosophy

A lightweight, local, privacy-respecting page-view counter for the
Dashboard — the kind of "X views today, most-viewed posts this week"
panel classic WordPress dashboards commonly showed via a simple stats
plugin, not a full analytics platform. No unique-visitor tracking, no
sessions/cookies, and no outbound requests to any third-party analytics
service — see LP-006's "statistics, not analytics" boundary. If a site
owner wants real traffic analytics (bounce rate, session paths, funnels),
that remains the job of a self-hosted tool (Plausible, Fathom, GoAccess).

Unlike LP-006 (which stayed in core because image/download stats have no
optional-tradeoff shape — see `CLAUDE.md`'s "Security fixes: core vs.
plugin" rule, which generalizes to any zero-downside-vs-genuine-tradeoff
call), this feature is a genuine tradeoff: some site owners want it, some
consider any visitor tracking at all — even fully local, aggregate-only,
no-third-party tracking — unwanted overhead or a privacy stance they'd
rather not take on by default. That makes it plugin-shaped, not
core-shaped.

Geo/referrer/browser/device breakdowns are in scope for this plugin (see
their own section below) — this line was lifted from the ticket's
original core-only scope specifically because a plugin's opt-in nature
already answers the "is this still just statistics, not analytics"
concern that kept breakdowns out of LP-006 and LP-077's original core
scope: nobody gets breakdowns they didn't choose to install. The plugin
still holds itself to **aggregate counts only, never per-visitor
records** — no raw IP address, no raw User-Agent string, and no full
referrer URL is ever persisted; see Privacy below for exactly what is
resolved-then-discarded versus stored.

#### Architecture Note

LP-006 (Media Statistics) explicitly could **not** track image views:
`MediaService::url()` returns a direct static file URL, so there is no
PHP-mediated request to hook a counter into without adding a dedicated
tracking route to every image render. A single post's view is different
— `SiteController::singlePost()` already is a real, unavoidable PHP
request (and, per its own docblock, is deliberately never opted into
`CacheManager`'s HTTP page cache in the first place, because it renders
a per-session CSRF comment form — see `markCacheableForGuests()`'s
docblock) — so a view counter here adds one lightweight write to a
request that was already hitting PHP, not a new hot path. Pages
(`SiteController::page()`) are cacheable for guests and are excluded
from v1 for the same reason LP-037's cache guidance exists: a page view
counter would need to either fight the HTTP cache (defeating the point
of caching it) or count on a cache MISS only (undercounting) — left as a
Future Expansion item rather than solved half-way here.

**Two minimal core hook additions this plugin depends on** (the hooks
themselves are generic and no-op unless something listens, matching the
`lumora_shield_enumeration_blocked` precedent Lumora Shield's own
Monitoring feature already established — core doesn't gain any tracking
logic of its own from adding them):

- `do_action('single_post_viewed', $post, $isGuest)` fired from
  `SiteController::singlePost()`, once per request, after the post is
  resolved — the plugin's listener does the actual guest-only check and
  recording; core doesn't need to know or care that view tracking exists.
- A dashboard-widget registration hook in `admin/views/dashboard.php`
  (none currently exists — every panel there is hardcoded core markup)
  so this plugin — and any future plugin — can add its own Dashboard
  panel without a core code change per plugin. Needs its own small design
  pass (where in the existing panel grid a plugin-contributed widget
  slots in, what data contract it's handed) since there's no precedent
  for this in the codebase yet; scope that design decision to whichever
  ticket implements it first, this one or a future one.

The plugin ships its own database table(s) via a normal numbered core
migration file (`install/migrations/00XX_*.sql`) — this codebase has no
separate plugin-migration mechanism, and Lumora Shield's own
`enumeration_attempts` table (migration `0055`) already sets the
precedent of a plugin-owned table shipping through the same core
migration sequence as everything else.

#### Goal

Give a site owner an at-a-glance sense of how much their published posts
are actually being read, directly on the Dashboard, without any
third-party tracking script or outbound network request — as an optional
plugin a webmaster only installs if they want it at all.

#### Data & Tracking

- [x] A new `post_views` table: one row per (post_id, calendar day), with
      a count column — daily aggregation, not a per-request log, so the
      table stays small and bounded (`~365 rows/year` per post, not one
      row per pageview) the same "store the rollup, not the event"
      shape `media_stats` uses for downloads.
- [x] `PostViewService::recordView(int $postId)` — a portable
      check-then-insert/update (mirrors `MediaStatsService::
      recordDownload()`'s SQLite-portable approach, not a MySQL-only
      `ON DUPLICATE KEY UPDATE`) incrementing today's row for that post,
      inserting one if today has no row yet. Called from the plugin's own
      `single_post_viewed` listener, not from core directly.
- [x] The listener only records when `$isGuest` is true — an
      already-logged-in visitor (the author previewing, an editor
      checking a post, an admin browsing their own site) never counts as
      a "view."
- [x] Gated behind the plugin's own `track_post_views` setting (its
      settings screen) — **built default off, not default on as
      originally written here**: unlike `media_track_downloads` (which
      only counts an already-deliberate click), this collects data on
      ordinary page views, so requiring one explicit "yes, track this"
      click after activating stays consistent with this ticket's own
      privacy-first framing, rather than a plugin silently starting to
      collect data the moment it's activated.
- [x] No bot filtering in v1 (a known simplification — see Future
      Expansion).

#### Geo / Referrer / Browser / Device Breakdowns

- [x] Four new daily-aggregate breakdown tables, each shaped like
      `post_views` (`view_date` + one dimension + a count column, upserted
      the same check-then-insert/update way) rather than a per-request
      log — site-wide, not per-post, since a per-post × per-dimension
      cross product would grow unbounded:
      - `view_stats_countries` (`view_date`, `country_code`, `count`)
      - `view_stats_referrers` (`view_date`, `referrer_domain`, `count`)
      - `view_stats_browsers` (`view_date`, `browser`, `count`)
      - `view_stats_devices` (`view_date`, `device_type`, `count`)
- [x] Geo: resolve the request IP to a country code via a local
      lookup (no outbound request to any IP-geolocation API) at the
      moment of the view; the raw IP is used only for that in-memory
      lookup and is never written to any column, log, or session — only
      the resolved `country_code` (or `null` if no lookup data has been
      imported, in which case the countries table simply doesn't
      accumulate rows). **Built as an admin-uploaded CSV import, not a
      bundled `.mmdb` database** — see this ticket's Context/Architecture
      note: a real MaxMind GeoLite2 database needs a free MaxMind
      account and can't be bundled or fetched automatically, and a
      hand-rolled binary `.mmdb` parser was real correctness risk for no
      benefit. `ViewStatsService::importGeoCsv()` parses MaxMind's own
      GeoLite2-Country **CSV** export (Blocks + Locations files, both
      streamed with `fgetcsv()`, never loaded whole into memory) into a
      flat `geoip_ranges` table, looked up via one indexed range query
      per view. IPv4 only in v1.
- [x] Referrer: read `HTTP_REFERER`, parse out the host only (discard
      path/query/fragment), and bucket same-site referrers (this site's
      own domain) out of the breakdown entirely — only external
      referring domains are meaningful for this widget. No referrer
      header present is its own bucket ("Direct / None"), not omitted.
- [x] Browser/device: parse `HTTP_USER_AGENT` at request time into a
      coarse browser family (Chrome/Firefox/Safari/Edge/Other) and
      device type (Desktop/Mobile/Tablet/Bot-or-Unknown) using a small,
      local pattern-matching helper (no third-party UA-parsing service
      call) — the raw User-Agent string itself is never stored, only
      the two resolved buckets.
- [x] The plugin's `single_post_viewed` listener additionally upserts
      today's row in all four breakdown tables alongside the per-post
      `post_views` upsert, in the same request/transaction.

#### PostViewService Queries

- [x] Total views for a post (all-time)
- [x] Views for a post over the last N days
- [x] Site-wide totals: today / this week / this month / all-time
- [x] Most-viewed posts over the last N days (a bounded, capped list —
      same "quick, capped listing" precedent as `MediaStatsService::
      mostDownloaded()`)
- [x] Top countries / top referring domains / browser breakdown / device
      breakdown over the last N days (each a bounded, capped list — same
      shape as "Most-viewed posts" above, backed by the four breakdown
      tables)

#### Dashboard Widget

- [x] A "Site Visitors" (or "Post Views") Dashboard panel, registered
      through the new dashboard-widget hook (see Architecture Note):
      today / this week / this month / all-time view counts, plus a
      short "Most Viewed" list (last 7 days) linking each post to its
      editor — mirrors LP-006's "Popular Downloads" widget's shape and
      its `upload_files`-style capability gate (here, gated on
      `edit_posts`), hidden entirely once there's no view data yet.
- [x] A secondary "Breakdowns" area within the same panel showing the
      last-7-days Top Countries / Top Referrers / Browser / Device lists
      from the queries above — each list hidden independently if its
      breakdown table has no rows yet (e.g. no geo database installed),
      rather than the whole panel failing.
- [x] Respects the `track_post_views` setting — hidden (not just empty)
      when tracking is off, so the panel never implies data that was
      never collected.

#### Per-Post Display

- [x] Total views shown on the admin Posts list as a Views column
      (shown while tracking is on), loaded for the whole page in one
      grouped query via the new `posts_list_columns`/`posts_list_column`
      core hooks. The post edit sidebar was not built.

#### Privacy

- [x] Keep all statistics local — no outbound requests (including for
      geo lookup, which must use a local database, not a hosted API),
      no third-party script, no session/cookie storage.
- [x] Never persist a raw IP address anywhere (row, log file, or
      session) — it is used only in-memory for the one-shot country
      lookup, then discarded. Never persist the raw `HTTP_USER_AGENT`
      string — only the two resolved browser/device buckets. Never
      persist a full referrer URL — only the referring host.
- [x] All four breakdown tables store day-level aggregate counts only;
      no table anywhere in this feature has a row that corresponds to a
      single visitor or a single request, so no query against this data
      can reconstruct an individual's activity.
- [x] Document the plugin, its `track_post_views` setting, and that
      geo/referrer/browser/device breakdowns share the same setting (no
      separate opt-out for the breakdowns alone — if tracking is off,
      none of it runs), in the plugin's own README/settings help text —
      not in core's `README.md`, since this is no longer a core feature.
- [x] Document the CSV import's source/license (MaxMind's own GeoLite2
      End User License Agreement — the admin's own account, not
      redistributed by this plugin) in the plugin's own README.

#### Performance

- [x] One upsert per guest post view, not a per-request-log write —
      bounded table growth (see Data & Tracking above).
- [x] The geo lookup and UA parse both run in-process against a small
      local database/pattern set — no network call, no measurable latency
      added to the single-post request this plugin piggybacks on.
- [x] Dashboard widget's queries stay a handful of bounded, indexed
      lookups (`post_id` + `view_date` index on `post_views`; `view_date`
      index on each breakdown table), not a per-post query in a loop.

 index on each breakdown table), not a per-post query in a loop.

#### Future Expansion

- [x] Basic bot/crawler filtering — `UserAgentParser::isBot()` (a deny-list of self-identifying crawlers, scrapers, monitors and HTTP clients, plus an empty User-Agent) is checked first in the `single_post_viewed` listener, so bots cost no database work and are never counted. Always on, with no setting, since a bot is never a reader.
- [x] Fold a view-count stat into the Classic Widgets "Statistics" widget — new `statistics_widget_items` core filter; the plugin adds an all-time Views line behind its own opt-in `stats_widget_show_views` setting (off by default, since it publishes the traffic figure).
- [x] Historical charts — the Stats page already had a Views Over Time chart; the Dashboard panel now has a 30-day inline-SVG trend line built from `PostViewService::dailyTotals()`.

#### Success Criteria

- A webmaster who doesn't want any view tracking never installs this
  plugin and has none of it — no table, no hook listener, no Dashboard
  panel, no per-request overhead.
- A site owner who installs it can see, at a glance from the Dashboard,
  roughly how much their site is being read, and a basic sense of where
  from (country, referring site) and how (browser, device type).
- No third-party service or outbound request is involved, including for
  geo resolution.
- No raw IP address, raw User-Agent string, or full referrer URL is ever
  persisted — only resolved, aggregate, day-level counts.
- Tracking can be fully disabled without uninstalling the plugin, in one
  setting that covers both the view counts and the breakdowns.
- Adding this does not measurably slow down single post page loads.

**Implemented (2026-08-28).** New plugin at
`content/plugins/visitor-stats/` (`PostViewService`, `ViewStatsService`,
`UserAgentParser`), migration `0056_create_visitor_stats_tables.sql`
(six tables), admin screen at `admin/views/visitor-stats/settings.php`
(wired into `admin/index.php`'s `$menu` the same `{slug}Active`-gated
way as Lumora Shield/Downloads/Contact Forms). Two new generic core
hooks this plugin depends on, both documented in
`docs/DEVELOPER-APIS.md`: `single_post_viewed` (`SiteController::
singlePost()`) and `dashboard_widgets` (`admin/views/dashboard.php`,
the first-ever plugin extension point for the Dashboard screen — no
other admin screen has an equivalent hook yet, noted in that doc).
`storage/geoip/` added alongside `storage/sessions|logs|cache` for the
admin-uploaded GeoLite2 CSVs (denied by the existing top-level
`storage/.htaccess`, so no new `.htaccess` was needed). New CSS:
`.lp-admin__widget-subheading` in `admin.css` for the Dashboard panel's
stacked breakdown lists. Covered by 31 new unit tests across
`PostViewServiceTest`/`ViewStatsServiceTest`/`UserAgentParserTest`
(SQLite-backed, including the Chrome-matches-Safari and
bot-vs-real-device UA-parsing gotchas, and a real CSV-import round
trip against hand-built fixture files); full suite green
(`PHP Test Suite/TEST_LOG.md`). `core-paths.php` updated to list the
new plugin directory — `CorePathsTest` caught this omission
immediately, worth remembering as a standing checklist item for any
future new bundled plugin/theme directory.

**Fixed (2026-08-28):** the GeoLite2 CSV browser upload on Settings
failed on real production data — `GeoLite2-Country-Blocks-IPv4.csv` is
routinely 20MB+, and PHP's own `upload_max_filesize`/`post_max_size`
(not something this screen can raise on its own; many hosts don't allow
overriding it at all) commonly caps well below that. Added an
alternative "Import From A Server Path" option, mirroring Media
Manager's own FTP-upload-then-scan pattern (LP-041): the admin uploads
both files to the server directly (FTP/SFTP, no PHP upload-size limit
involved) and only supplies the containing directory — the two exact,
hardcoded filenames are the only files ever read from it, so a
free-form "arbitrary file path" disclosure risk never enters the
picture regardless of which directory is given. Verified end-to-end
against the dev install (a real directory + fixture CSVs, confirmed the
range table populated correctly).

**Added (2026-08-28), same follow-up:** even the server-path option
still meant unzipping GeoLite2's own CSV download by hand first, and a
plain browser upload of the still-sizable Blocks CSV could hit a
request timeout on a slow connection, not just a size cap. Both import
forms now accept MaxMind's `.zip` download directly — a new
`ViewStatsService::extractGeoZip()` (PHP's `ZipArchive`, gated behind a
clear error if that extension isn't enabled) matches the two needed
entries by basename rather than a fixed path, since MaxMind nests them
inside a dated subfolder (`GeoLite2-Country-CSV_YYYYMMDD/...`) that
varies release to release, and stream-copies just those two entries to
disk without ever writing the ZIP's own folder structure. The two
already-unzipped CSVs remain supported as a fallback (a `<details>`
disclosure on the upload form; the server-path form now accepts either
a `.zip` file or a directory). Both import handlers also call
`set_time_limit(0)` now, matching the WordPress Importer's own
precedent for the same class of slow, one-time admin operation. 3 new
unit tests (a real MaxMind-shaped fixture ZIP, a ZIP missing a required
CSV, a non-ZIP file), plus a live end-to-end check on the dev install
(a hand-built fixture ZIP uploaded through the real form, confirmed the
range table populated and the extracted CSVs landed correctly).

**Added (2026-09-04):** a full **Visitor Stats → Stats** report page
(`admin/views/visitor-stats/stats.php`), separate from the Dashboard
widget, modeled on Lumora Gallery's own Visitor Stats admin screen: four
stat tiles (today / 7 days / 30 days / all-time), a 7/30/90-day range
toggle, a "Views Over Time" bar chart (zero-filled per day, via new
`PostViewService::dailyTotals()`), and Top Posts/Top Referrers/Top
Countries/Browser/Device breakdowns for whichever range is selected —
each independently hidden when its table has no rows yet, same as the
Dashboard widget. Deliberately does **not** include a "Who Is Online"
panel — Gallery's version needs live per-visitor session tracking, which
directly conflicts with this ticket's own "aggregate counts only, never
per-visitor records" privacy stance (see Philosophy above); reproducing
it here would be a regression against that boundary, not a feature
parity item. New menu child `visitor-stats/stats`, now this plugin's
default landing page (`settings` remains reachable as a second child).
Dashboard widget gained a "View full report" link to the new page. New
CSS: `.lp-stats__*` in `admin.css` (stat tiles, range toggle, bar chart)
— bar widths set via the existing `data-style-width` convention
(`dynamic-style.js`), never inline `style=`, since the admin CSP's
`style-src` has no `unsafe-inline`. 3 new unit tests for
`dailyTotals()` (zero-fill, cross-post summing, range exclusion); full
suite green.

**Fixed (2026-08-28), same follow-up:** even with `set_time_limit(0)`
lifting PHP's own execution cap, a real GeoLite2 import (~450k Blocks
rows) still failed with a "Request Timeout" — confirmed the import
itself was completing correctly server-side (the Status line already
showed the full range count immediately after), so the failure was the
webserver/proxy layer timing out the HTTP response before it could be
delivered, not anything PHP-side. A single-request synchronous import
is the wrong shape for this operation on a shared host regardless of
PHP's own limits, so the import is now staged across multiple requests:
`ViewStatsService::importGeoCsvBatch()` processes up to 20,000 Blocks
rows per call using `fseek()`/`ftell()` to resume from an exact byte
offset (stateless — no server-side session/job state, matching this
codebase's existing "batch-per-request" precedent from
`ThumbnailService::queueForBulkRegeneration()` and Media Import's own
continue-loop). `importGeoCsv()` itself now just loops
`importGeoCsvBatch()` internally, so every existing caller/test keeps
working unchanged. On Settings, uploading/pointing at the CSVs no
longer imports synchronously — it only resolves the files into
`storage/geoip/` and redirects to a "ready" state; a `<form
id="geoip-import-continue">` (reusing `thumbnail-bulk.js`'s existing
`CONTINUE_FORM_IDS` auto-submit pattern, now including this form's id)
then drives one batch per request, showing a running "N ranges loaded
so far…" status and auto-advancing via JavaScript until done, with a
plain "Continue Import" button as the no-JavaScript fallback. 3 new
unit tests (multi-batch resumption, the exact-multiple-of-batch-size
edge case, and the "only truncate the table on the first batch"
invariant); full suite green. Verified live end-to-end against the dev
install with a 45,000-row fixture (3 batches, confirmed the running
count advanced 20,000 → 40,000 → 45,000 and the final range count
matched exactly), then the test data was truncated from the dev
database afterward.

### LPP-036. Site Analytics Plugin

**Status:** Complete

#### Goal

A bundled plugin, `site-analytics`, that adds a third-party traffic-statistics service to a site without anyone pasting code into the page. The administrator picks a provider and enters its site ID or domain; the plugin builds the tracking tag itself and widens the Content-Security-Policy for that provider's hosts only. This replaces LP-034's rejected "Analytics code field", "Additional scripts", and "Header HTML" settings: a free-form code box would make every install's CSP weaker, while a provider picker keeps the policy as tight as the provider needs.

Visitor Stats (LPP-014) stays the built-in, cookie-free, no-third-party counter. This plugin is for people who want an external service (Plausible, Fathom, Matomo, Google Analytics) and accept that tradeoff.

#### What exists today

- Themes fire `do_action('head_assets')`, which is where the tag belongs, so no theme needs editing.
- The site's CSP allows no inline scripts, so a provider whose snippet needs inline code (Google Analytics' `gtag('config', ...)`) has to be started from a small external script file carrying its settings in `data-*` attributes, the same way the media viewer gets its settings.
- The `csp_directives` filter lets a plugin add script and connect hosts.
- Per `CLAUDE.md`, a site-specific one-off belongs in `custom plugins/`; this is the generic version every install might want, so it is a bundled plugin.

#### Checklist

#### Providers and output

- [x] Add a provider setting with: None (the default), Plausible, Fathom, Matomo, and Google Analytics 4. Each provider shows only its own fields (for example Plausible's domain and optional self-hosted script URL, Matomo's tracker URL and site ID, Google's measurement ID).
- [x] Output the provider's tag on `head_assets` as an external `<script defer src=...>` with settings in `data-*` attributes, never an inline script, and nothing at all while the provider is None.
- [x] For providers that need initialization code, ship a small plugin-owned script file that reads its settings from `data-*` attributes and starts the provider.
- [x] Validate every field (domain, URL, ID formats) and allow only `https://` hosts; escape every value in the output.

#### Content-Security-Policy

- [x] Add only the selected provider's script and connect hosts to the policy through the `csp_directives` filter, and nothing while the provider is None.
- [x] Show the hosts being allowed on the settings screen so an administrator can see exactly what the policy now permits.

#### Privacy and control

- [x] Option to skip tracking for signed-in users (on by default), so the author's own visits don't count.
- [x] Honor the browser's Do Not Track and Global Privacy Control signals when the "Respect Do Not Track" option is on (on by default).
- [x] Do not track the admin, the maintenance page, or the preview of an unpublished post.
- [x] Add a note on the settings screen that Google Analytics sets cookies and may need a consent notice, while Plausible and Fathom are cookie-free; consent banners themselves are out of scope.

#### Search engine verification tags

- [x] Optional fields for the Google Search Console and Bing verification meta tags, output in the `<head>` with no inline script, since these are the other common reason people want to edit the header.

#### Admin screen

- [x] A Settings screen that follows core styling: a headed panel per section, core field classes, and an on/off switch for the skip-signed-in and Do Not Track options.
- [x] The plugin itself makes no external requests; only visitors' browsers contact the chosen provider.

#### Tests and docs

- [x] Unit tests: the tag for each provider, nothing output for None, field validation rejecting non-https hosts and malformed IDs, the CSP additions per provider (and none for None), skipping signed-in users, and Do Not Track.
- [x] Browser-verify with a provider selected that the tag appears, the CSP header allows its host, and the console shows no CSP violation; then with None that the page is unchanged.
- [x] Plugin README (what each provider needs and what it allows through the CSP), `docs/CHANGELOG.md`, and `docs/DEVELOPER-APIS.md` if it adds any hook.

#### Not in this ticket

A free-form "paste any script or HTML" box (rejected: it would weaken the CSP on every install; a one-off belongs in a custom plugin). Consent banners. A traffic dashboard inside Lumora Press (Visitor Stats is the built-in counter).

## 1.0.1 (2026-11-06)

## LP-233. Database Session Handler Deprecated on PHP 8.6

**Status:** Complete — pending migration to HISTORY.md at next Release

Bug found testing on PHP 8.6.0RC4. `DatabaseSessionHandler` implements only `SessionHandlerInterface`, so PHP 8.6 deprecates registering it with `session_set_save_handler()` because it has no `create_sid()` or `validateId()` method, and warns that both will be required in PHP 9.0. The default (database) session store therefore logs two deprecations on every request. Implementing `SessionIdInterface` and `SessionUpdateTimestampHandlerInterface` fixes it on 8.2 through 8.6. `updateTimestamp()` matters beyond the warning: once the interface exists PHP's lazy write calls it instead of `write()` for an unchanged session, so it has to refresh `last_activity` or an idle-but-active session would expire early. `create_sid()` can't call `session_create_id()`, which would recurse back into the handler.

- [x] `DatabaseSessionHandler` implements `SessionIdInterface` (`create_sid()`) and `SessionUpdateTimestampHandlerInterface` (`validateId()`, `updateTimestamp()`) with the same fail-safe logging as its other methods.
- [x] `SessionManager` turns on `session.use_strict_mode`, so a session ID the store doesn't know is replaced instead of adopted (session fixation).
- [x] Unit tests for the three new methods, including an unknown ID, a missing table, and `updateTimestamp()` refreshing `last_activity` without touching the data.
- [x] Integration test on MySQL/MariaDB: `updateTimestamp()` succeeds when the timestamp doesn't change within the same second.
- [x] Fix the test-only `ReflectionMethod::invokeArgs()` deprecation in `SiteControllerReadingSettingsIntegrationTest` (static methods are invoked with a `null` object).
- [x] Full suite on PHP 8.2, 8.3, 8.4, 8.5 and 8.6 passes with no warnings or deprecations.


## LP-234. Clearer Lumora Gallery Shortcode Names and a Blank Image ID Shortcode

**Status:** Complete — pending migration to HISTORY.md at next Release

The Insert Shortcode picker listed `[lumora_gallery_album]` as "Gallery Album", which reads like a picker for one album when the shortcode also covers folders, counts and specific images. Rename the Lumora Gallery entries so they're recognisable as a group, and add a picker entry that inserts `[lumora_gallery_album image_id=""]` with the attribute left empty, so image ids copied from the Gallery can be pasted straight in. The picker normally omits an empty attribute, so `ShortcodeField` gains an `alwaysInclude` flag.

- [x] Picker entries renamed to "Lumora Gallery — Album" and "Lumora Gallery — Newest Images".
- [x] New picker entry "Lumora Gallery — Images by ID" inserting `[lumora_gallery_album image_id=""]` (and, with the Gallery connection select, `gallery` only when non-default).
- [x] `ShortcodeField::$alwaysInclude` keeps an attribute in the inserted text even when empty; the editor picker honours it.
- [x] Unit tests, plugin README and Shortcodes docs updated.


## 1.1.0 (2026-11-13)

## LP-235. Install ping: one install ID per site, and a test that settings export leaves it out

**Status:** Complete — pending migration to HISTORY.md at next Release

Found while building the same feature for Lumora Fiction. `InstallPingService` keeps one random `install_uuid` for the life of the installation, so a backup restored on a second host, or a copied install folder, reports under the same ID as the original and the install-tracking-server counts one site where there are two. Settings export is already safe, since `SettingsPortabilityService` exports only the fields listed in `PORTABLE_FIELDS` and nothing under Privacy is in it, but no test holds that line.

- [x] Tie the ID to the site address: next to `install_uuid` store a hash of the configured site address, compare it just before a ping is sent, and when it differs make a new ID and store the new hash; the hash stays local and is never sent, so the payload keeps exactly `install_uuid`, `version` and `php_version`; a restore on the same address keeps its ID, and a moved domain counting as a new install is accepted for an anonymous counter
- [x] Regression test: exporting settings never contains `install_ping_enabled` or `install_uuid`, and importing a file that carries both keys writes neither
- [x] Tests for the address check: an unchanged address keeps the ID, a changed address makes a new one, and the hash is never in the payload
- [x] Documented: the README's install ping section (one ID per site address), `docs/CHANGELOG.md`

## LP-236. Settings menu: group the long submenu and merge overlapping screens

**Status:** Complete — pending migration to HISTORY.md at next Release

Settings had 16 flat submenu entries, too many to scan. The submenu is now split into labelled purpose groups, Cache folded into Performance as a tab, and Maintenance Mode moved under Maintenance, where it belongs as an operational switch. Redirects stays under Settings.

- [x] Submenu groups: Site (General, Reading, Writing, Media, Embeds), Content & URLs (Permalinks, Redirects, Search, Discussion), People & Privacy (Registration, Privacy, Security), Performance & Traffic (Performance, plus Analytics while its plugin is active); a child's optional `group` key in the admin menu array drives a non-clickable heading in the sidebar, with styles for the expanded sidebar and the collapsed flyout
- [x] Settings › Cache becomes a Cache tab on Settings › Performance (tabs: Speed, Cache); each tab keeps its own form, notices, and purge actions, and saves land back on the same tab
- [x] Settings › Maintenance Mode moves to Maintenance › Maintenance Mode; the Dashboard toggle, the sidebar alert, and the theme-preview bar's "Back to settings" link point at the new address
- [x] Old addresses keep working: `settings/cache` redirects to `settings/performance?tab=cache`, `settings/maintenance-mode` to `maintenance/maintenance-mode`
- [x] Lumora Gallery moves from its own top-level menu entry to Plugins › Lumora Gallery (Settings and Shortcodes tabs), beside a new "Installed Plugins" child that stays served at `/plugins`, so existing links and form posts keep working; old `lumora-gallery-shortcodes/*` addresses redirect
- [x] Tests: a contract test for the grouping, the moves, the redirects, and the sidebar markup; existing menu and panel-header tests updated for the moved views
- [x] Documented: `docs/CHANGELOG.md`, `docs/FEATURES.md`, `docs/DEVELOPER-APIS.md`

## LP-237. Admin menu: merge related screens into tab sets and sections

**Status:** Complete — pending migration to HISTORY.md at next Release

Follow-up to LP-236. Several top-level sections have sibling screens that are really one task (importing and exporting, uploading and importing media, custom CSS and the theme editor, a user list and your own profile). Those pages run stepped or AJAX flows that post back to their own address, so they are joined by a tab strip of links between real pages, not by loading several views into one page. Every old address keeps working.

- [x] Menu mechanism: a child entry may be `hidden` (routable but not in the sidebar) and may list `tabs`; the active child's tab strip is drawn above the page title, the sidebar highlights the owning entry, and the parent link goes to the first child the user may open
- [x] Maintenance: Import and Export become one "Import / Export" entry with Import and Export tabs
- [x] Appearance: Custom CSS and Theme Editor become one "Code" entry with two tabs; Reset Theme Options leaves the menu and becomes a button on Customize (the page stays, with a way back)
- [x] Media Manager: Upload and Import from Server become tabs of the Media entry, next to the library
- [x] Users: Users becomes a section with "All Users" and "My Profile" children; My Profile moves to `users/profile` (old `profile` address redirects) and stays open to every signed-in role
- [x] Tests for the new menu keys and redirects; documented in `docs/CHANGELOG.md` and `docs/DEVELOPER-APIS.md`

## LP-238. Content Tools menu section, and Visitor Stats under Dashboard

**Status:** Complete — pending migration to HISTORY.md at next Release

Downloads, Link Directory and Contact Forms each take a top-level sidebar slot between Media and Comments. They become one "Content Tools" section with a heading per tool. The sidebar gains no third level: the three tools stay routable at their current addresses, hidden from the top level, and the Content Tools entries link to them, so no view or plugin URL moves. Visitor Stats moves under Dashboard.

- [x] Menu mechanism: a sidebar-only section whose children point at existing routes (`route`), with the section open and the child highlighted while one of those routes is showing
- [x] Content Tools section with Downloads (All Downloads, Add New, Import from GitHub, Categories), Link Directory (All Links, Add New, Categories, Export / Import) and Contact Forms (All Forms, Add New, Submissions, Settings) under group headings, each shown only while its plugin is active
- [x] Dashboard becomes a section with Overview and Visitor Stats children; Visitor Stats keeps Stats and Settings as tabs
- [x] Old top-level entries stay routable so every plugin link and form post keeps working
- [x] Tests for the section, its visibility rules, and the Dashboard children; documented in `docs/CHANGELOG.md` and `docs/DEVELOPER-APIS.md`

## LP-239. One Shortcodes reference page, grouped by plugin

**Status:** Complete — pending migration to HISTORY.md at next Release

Media Manager, Downloads, Link Directory and Lumora Gallery each had their own "Shortcodes" reference screen. They become tabs of a single Posts › Shortcodes page, where a writer looks them up. Tabs for a plugin's shortcodes appear only while that plugin is active.

- [x] New Posts › Shortcodes page with a tab per source: Media, Downloads, Link Directory, Lumora Gallery
- [x] The four old reference screens leave their menus; their addresses redirect to the matching tab
- [x] Lumora Gallery drops its Shortcodes tab and becomes the Settings screen alone; links to the old screens (Plugins screen action links, Insert Shortcode reference, READMEs, in-page notices) point to the new page
- [x] Tests for the page, the redirects, and the removed menu entries; documented in `docs/CHANGELOG.md`, `docs/DEVELOPER-APIS.md`, and the affected plugin READMEs

## 1.2.0 (2026-11-14)

## LP-240. Editors: insert several images or files at once

**Status:** Complete — pending migration to HISTORY.md at next Release

Today the post/page editors insert one image or file per trip through the Media picker, so a post with a dozen images means a dozen round trips. Let the picker select several items and insert them all in one go, in every editor mode (Visual, Markdown, HTML). Items should land in the order they were selected.

Implemented 2026-11-14 in `admin/assets/js/content-editor.js` and `admin.css`. The Insert Image picker gains an opt-in "Select Several" mode (`openMediaPicker(container, onSelect, {multiple, group})`): tiles toggle on click, Shift-click selects a range, each selected tile shows its order number, and a bar shows the count with Clear and Insert. One shared Size / Link To / Alignment step (`buildBatchPayloads()`) then calls `onSelect` once per image with `batchIndex`/`batchSize`, wrapped in `cm.operation()` (Markdown) or one `undoManager.transact()` (Visual). Insert File became a checkbox list (files only; audio and video stay single) passing `payload.items`. The edit and swap pickers stay single-select. The HTML editor is the Visual editor's source-code mode, so it shares the Visual path. Browser-verified on the dev install in Visual and Markdown: selection order, range select, one-step undo, single insert unchanged, file links, and a two-file upload joining the selection (test files deleted afterwards). Tests: `PHP Test Suite/Unit/EditorMultiInsertContractTest.php` (the picker is browser script, so these are source contract checks).

- [x] Media picker used by the editors allows selecting multiple items (click to toggle, Shift-click for a range, and keyboard-accessible), with a visible count and a clear-selection control
- [x] One "Insert" action adds every selected item at the cursor: images as images, other files as links, each following the same markup/size/alignment/link defaults a single insert uses today
- [x] Works in the Visual (TinyMCE), Markdown (EasyMDE) and HTML editors, and for both the post and page editors
- [x] Upload tab: files uploaded from inside the picker can be selected and inserted together without leaving it
- [x] Single-item insert behaves exactly as before; no change for authors who pick one file
- [x] Respects upload/media capabilities, escapes alt text and titles, and keeps CSP-compliant markup (no inline scripts or styles)
- [x] Styling in the admin stylesheet, dark mode and narrow-screen layout included
- [x] Unit tests for the multi-insert markup builder; browser-verify in all three editors
- [x] Documented in `docs/CHANGELOG.md` and the README's editor section

Inserting the selected images as a gallery grid or a single gallery shortcode moved to LP-241, since it is a separate decision from the plain multi-insert.

## LP-241. Editors: insert selected images as a gallery

**Status:** Complete — pending migration to HISTORY.md at next Release

LP-240 inserts several selected images as separate images. Let the same selection optionally be inserted as one gallery instead.

Implemented 2026-11-14. The Lumora Gallery plugin's "Images by ID" shortcode reads a separately installed Lumora Gallery site, not Media Manager items, so it cannot take this selection. Core's `[lumora_folder_gallery]` gained an `ids="12,15,20"` attribute instead (`FolderGalleryShortcode`: explicit order kept, missing or non-image IDs skipped, capped at 200, `ids` wins over `folder_id`). The batch step of the Insert Image picker has an "Insert As" choice (Separate images / One gallery) that hides Alignment, starts the size at Thumbnail, and calls `options.insertGallery(shortcode)`, supplied by both editors. Because the shortcode is core, the option is always available, so the plugin-inactive condition below no longer applies. Browser-verified in Markdown and Visual on the dev install; the public render is covered by unit tests, not checked on the live page. Note: in the in-app browser pane the picker dialogs are not removed from the page after closing (the `close` event does not arrive there), with the pre-LP-240 script too, so it is a pane quirk.

- [x] Decide the output: a shortcode listing the chosen image IDs, or a grid of ordinary images
- [x] The batch settings step offers "Insert as gallery" with the gallery's own options (size, link)
- [x] Works in the Visual and Markdown editors
- [x] Tests and documentation

## 1.3.0 (2026-11-28)

## LP-242. Detect Missing or Ignored `.htaccess` Rewrites at Install Time

**Status:** Complete — pending migration to HISTORY.md at next Release

First reported by a user who installed under a subdirectory (`/lp`) on LiteSpeed: the installer finished and the front page loaded, but `/lp/admin/` showed "Direct access is not permitted." and `/lp/admin/login` returned the web server's own 404. Both symptoms mean the root `.htaccess` rewrite to `index.php` isn't running (most likely the dotfile was skipped when uploading or extracting, since file managers and FTP clients hide dotfiles by default). The front page still works without it because `DirectoryIndex` serves `index.php`, so nothing at install time tells the user anything is wrong, and the failure only shows up at the first admin login.

- [x] The installer's requirements step or its success screen checks that the root `.htaccess` exists, and warns if it doesn't, naming the likely cause (hidden files skipped during upload) and the fix.
- [x] The installer also probes that a rewritten URL actually reaches the app (for example a request to a non-existent path under the install base returning the app's own response rather than the web server's 404), and shows a non-blocking warning on the success screen if it doesn't, since the host may ignore `.htaccess` even when the file is present. The probe must work on a subdirectory install and must never block installation.
- [x] The success screen's "log in" link stays usable when the warning shows, and the warning wording is plain language with no internal names or ticket IDs.
- [x] `docs/TROUBLESHOOTING.md` gains an entry for "Direct access is not permitted." on `/admin/` and a web-server 404 on `/admin/login`, covering hidden dotfiles, a host that ignores `.htaccess`, and non-Apache/LiteSpeed servers.
- [x] `README.md` install instructions note that `.htaccess` must be uploaded and that dotfiles are hidden by default in many file managers and FTP clients.
- [x] Unit tests for the `.htaccess` existence check and the probe result handling, including a subdirectory base path.

## LP-243. Recover From Missing or Broken Plugins and Themes

**Status:** Complete — pending migration to HISTORY.md at next Release

Press should handle a deleted or broken plugin or theme the way WordPress does: the site keeps running where it can, whatever can't be used is taken out of service, and the administrator is told what happened and how to fix it.

Current behavior (from reading the code on 2026-11-28, not reproduced):

- `PluginManager::load()` silently returns `false` when `content/plugins/{slug}/{slug}.php` is missing, and the slug stays in the `active_plugins` option.
- `admin/index.php` builds menus and gated screen sections from that option rather than `PluginManager::loaded()`, so screens belonging to a missing plugin fail with "class not found" (HTTP 500). Maintenance › Tools fails as a whole when Dummy Content or Lumora Sweep is missing, Import and Settings › Analytics follow the same pattern, and the contact form submission route is registered from the option too.
- A plugin whose folder is gone isn't listed on the Plugins screen, so it can't be deactivated there. The Removed Bundled Plugins panel says a restored plugin comes back inactive, but the slug is still in `active_plugins`.
- The `require_once` in `PluginManager::load()` is unguarded, so a syntax error or a missing `src/` file in one active plugin takes down the public site and the admin.

### Missing plugin files

- [x] An active plugin whose main file is missing is deactivated automatically when an administrator opens the Plugins screen, with a notice naming each plugin and saying its file no longer exists. A public page load never rewrites `active_plugins`.
- [x] Admin menus, gated screen sections, and plugin routes are built from the plugins that actually loaded, so no admin screen or route fails because an active plugin is missing or didn't load.
- [x] A restored bundled plugin comes back inactive, matching what the Removed Bundled Plugins panel says.

### Fatal errors

- [x] Activating a plugin (single, bulk, or "activate now" after an install) first loads it in a protected way. A plugin that triggers a fatal error stays inactive and the administrator sees why.
- [x] A fatal error while loading or running a plugin is attributed to that plugin and logged. Visitors see a generic "critical error" message with no paths or stack traces.
- [x] The administrator is emailed a time-limited, single-purpose recovery link, rate limited so repeated failing requests don't send repeated mail. The email names the failing plugin.
- [x] Opening the recovery link and signing in starts recovery mode: the failing plugin is paused for that session only, the admin stays usable, a banner says recovery mode is on, and the Plugins screen shows the error with Deactivate and Resume actions and a way to leave recovery mode.
- [x] Recovery mode requires a normal administrator sign-in. The link alone grants no access, expired or tampered tokens are rejected, and visitors are unaffected by another session's paused plugins.
- [x] Errors that can't be caught (such as redeclaring a function) are still attributed to the plugin, so the recovery link works for them too.

### Themes

Themes get the same treatment as plugins. Current behavior (from reading the code on 2026-11-28, not reproduced):

- When the active theme's `style.css` is missing, `bootstrap.php` renders with Lumora Classic for that request and leaves the `active_theme` option alone. Appearance › Themes shows Lumora Classic as active with no explanation, and Customize changes apply to Lumora Classic.
- A missing required page template makes the pages using it return HTTP 500. A missing `header.php` or `footer.php` is skipped silently by `renderPartial()`.
- A syntax error or fatal error in the active theme's `functions.php` takes down the public site and the admin.
- Only the active theme is protected from deletion, so Lumora Classic can be deleted while another theme is active. With both the active theme and Lumora Classic gone, public pages fail.

- [x] When the active theme is missing or lacks a required file, Lumora Classic is used. Opening Appearance › Themes then switches `active_theme` to it and shows a notice naming the broken theme and what is wrong with it. A public page load never rewrites the option.
- [x] Required templates are checked after activation too, so a theme that loses one triggers the fallback instead of failing page by page or rendering without its header or footer.
- [x] Lumora Classic can't be deleted from the Themes screen, singly or in bulk.
- [x] If neither the active theme nor Lumora Classic can render, visitors see the generic critical error message, the failure is logged, and the admin stays usable.
- [x] Activating a theme first loads its `functions.php` in a protected way. A theme that triggers a fatal error isn't activated and the administrator sees why.
- [x] A fatal error in the active theme, in `functions.php` or in a template, is attributed to the theme, logged, and covered by the recovery email.
- [x] In recovery mode the failing theme is replaced by Lumora Classic for that session only, and the Themes screen shows the error.

### Documentation and tests

- [x] `docs/TROUBLESHOOTING.md` covers recovery mode and the manual fallback of renaming or deleting the plugin's or theme's folder when no email arrives.
- [x] `README.md` describes the behavior for site administrators, and `docs/DEVELOPER-APIS.md` and `docs/THEME-DEVELOPMENT.md` record any new or changed plugin and theme lifecycle behavior and hooks.
- [x] Unit tests for missing-file deactivation, protected activation, error attribution, recovery token handling and paused plugins, plus a regression test for admin screens with a missing active plugin.
- [x] Unit tests for the theme fallback and notice, the required-template check, fallback theme delete protection, protected theme activation and the paused theme in recovery mode.

## LP-244. Optional Data Cleanup When Deleting a Plugin

**Status:** Complete — pending migration to HISTORY.md at next Release

Deleting a plugin removes only its folder, so its database rows, settings and stored files stay on the server with no way to erase them from the admin. That includes contact form submissions (personal data) and saved tokens, secret keys and database connection details. The administrator should be able to choose to remove a plugin's data when deleting it.

Current behavior (from reading the code on 2026-11-28, not reproduced):

- `PluginInstaller::delete()` only removes the plugin's directory. There is no uninstall step, and no activation or deactivation hook either.
- The bundled plugins' tables and the `users.recent_emoji` column are created by core migrations in `install/migrations/`. A migration already recorded as run won't recreate a dropped table, so cleanup must empty these tables rather than drop them, unless table creation first moves into the plugins.

### Uninstall support

- [x] A plugin can supply an uninstall routine that runs when it is deleted with data removal chosen. It works while the plugin is inactive, without loading the plugin's normal bootstrap.
- [x] Deleting a plugin (single or bulk) offers to delete its data as well. The option is off by default, says what will be erased and that it can't be undone, and is only offered for plugins that supply a routine. Deactivating or updating a plugin never removes data.
- [x] If the routine fails, the plugin's files are kept, and the administrator sees an error that exposes no paths or stack traces. The failure is logged.
- [x] Reinstalling or restoring a plugin after its data was removed works, with default settings and usable tables.

### Backup note before data removal

- [x] For every plugin that stores content or records an administrator would want to keep, the delete prompt shows a note, before anything is erased, advising them to download a backup first. It links to where that backup is made and says plainly what the backup leaves out. Plugins holding only settings or caches show no note.
- [x] Contact Forms: points to the CSV/JSON export on Submissions, and says it covers neither form definitions nor uploaded attachments, so a database backup and a copy of the uploads are needed for those.
- [x] Link Directory: points to Link Directory › Export / Import.
- [x] Downloads: points to Downloads › Export / Import once LPP-041 exists; until then, to a database backup, which doesn't include the downloadable files.
- [x] Visitor Stats and Lumora Shield: point to a database backup on Maintenance › Updates.
- [x] Confirm during the audit what each export and the database backup actually include, so no note promises more than the backup holds.

### Bundled plugins

Each routine removes only what its own plugin created. Content that has become normal site content (posts, pages, comments, media library items, redirects, imported or generated content) is kept.

- [x] Audit every bundled plugin's tables, columns, options, per-user settings, notifications, scheduled state and `storage/` files before writing its routine.
- [x] Contact Forms: forms, submissions, settings including CAPTCHA keys, and `storage/contact-form-uploads`.
- [x] Downloads: download, category and GitHub source records, and GitHub settings including the token.
- [x] Visitor Stats: view and statistics records, settings, and `storage/geoip`.
- [x] Link Directory: links and categories.
- [x] Lumora Shield: settings and spam event records.
- [x] Emoji Picker, Font Awesome, Site Analytics and Lumora Gallery Shortcodes: settings, users' recent emoji, and cached icons.
- [x] Lumora Sweep, Dummy Content and WordPress Importer: remaining settings and working files.

### Documentation and tests

- [x] `README.md` and each affected plugin's README say what deleting a plugin keeps and what data removal erases. `docs/DEVELOPER-APIS.md` documents the uninstall routine.
- [x] Tests for deleting with and without data removal, the failure case, reinstalling afterwards, and each bundled plugin's routine, including that other plugins' and core data are untouched.

## LPP-041. Downloads Export and Import

**Status:** Complete — pending migration to HISTORY.md at next Release

The Downloads plugin has no export (from reading the code on 2026-11-28). Maintenance › Export may carry uploaded download files along as ordinary media, but not the download records, and the database backup only restores a whole site. Add a Downloads › Export / Import screen that moves downloads to another Lumora Press site or keeps a copy of them, following Link Directory's own Export / Import.

### Export

- [x] A Downloads › Export / Import screen, restricted and CSRF protected like the other Downloads screens, with the core headed panels.
- [x] One export file holds every category (including its hierarchy) and every download: title, description and its format, category, folder, status, type, dates and download count.
- [x] The files behind uploaded downloads, their thumbnails and images used in descriptions travel with the export. Large libraries must export within shared-hosting memory and time limits, using the in-place stepped progress pattern, and any missing or skipped file is reported.
- [x] External-link downloads keep their destination URL.
- [x] GitHub source links are included so imported downloads can still be checked for updates. The GitHub token and other saved credentials are never exported.

### Import

- [x] Importing adds the file's categories and downloads without changing or removing anything already on the site. The screen says that importing the same file twice creates duplicates, or detects and skips them.
- [x] Imported files go through the normal upload validation and size and type limits, and archive paths are checked against directory traversal. A rejected or oversized file is skipped and listed afterwards.
- [x] Media items, redirects and thumbnails are recreated on the importing site, and description images point at the new copies.
- [x] Import shows in-place progress, can't half-create a download, and reports a malformed or unrecognized file without exposing paths or stack traces.

### Documentation and tests

- [x] The plugin's README and the root `README.md` describe what the export includes and leaves out.
- [x] Tests for a round trip (including external links, categories, thumbnails and GitHub sources), missing and rejected files, malformed input, and credentials being absent from the export.

## 1.4.0 (2026-12-04)

## LP-245. False Reverse Proxy Warning When the Server Restores Visitor Addresses

**Status:** Complete — pending migration to HISTORY.md at next Release

Settings &rsaquo; Performance &rsaquo; Speed shows "Reverse proxy: Needs attention" whenever a request carries `X-Forwarded-For` or `CF-Connecting-IP` and the trusted proxy list is empty (`PerformanceCheckService::proxy()`). On a server that already restores the visitor address before PHP runs, `REMOTE_ADDR` is correct and still matches the forwarded header, so the warning is wrong and nothing needs configuring. Seen on a live Cloudflare site on 2026-11-28.

- [x] Report OK, saying the server already supplies the visitor address, when the trusted list is empty and `REMOTE_ADDR` matches the forwarded visitor address (compare normalised addresses, including IPv6 and multi-hop `X-Forwarded-For`).
- [x] Keep the warning when the forwarded address differs from `REMOTE_ADDR`.
- [x] Unit tests for both cases.
- [x] Update `docs/CLOUDFLARE.md`, which currently says the warning can be ignored in one setup.

## LP-246. Page Content Rendered More Than Once Per Request

**Status:** Complete — pending migration to HISTORY.md at next Release

For a post or page without an excerpt, `header.php` calls `content_plain_text()` to build the social description, which runs the full render (Markdown/sanitizer, filters, and every shortcode); the template then renders the same content again. It happens even when a custom meta description replaces the result. `post_reading_time` and excerpt helpers in `content-display-functions.php` also call `content_plain_text()`. Download descriptions add one `MediaService::findByFilePath()` query per upload image on each pass. Found on 2026-12-01 in a live error log, where a database query timed out during the header render; the extra work is not confirmed as the cause of the timeouts or of the `max_user_connections` errors.

- [x] Render a given item's content at most once per request for plain-text uses, fixed in core so bundled and custom themes benefit without template changes.
- [x] Skip building the content-based description when a custom meta description already provides it, updating Lumora Classic and every theme under `custom themes/`.
- [x] Reuse media lookups by file path within a request.
- [x] Check that shortcodes with per-render behaviour (pagination, unique element IDs, enqueued assets) still work. Display rendering is not cached, so they behave as before; a page without a custom meta description or excerpt still renders twice (once for plain text, once for display).
- [x] Unit tests, including one counting shortcode runs for a page without an excerpt.

## LP-247. Quick-Adding a Second Category Fails in the Post Editor

**Status:** Complete — pending migration to HISTORY.md at next Release

The post editor's quick-add sends a single-use `add_category` token. `PostsController::quickAddCategory()` returns no replacement and `admin/assets/js/category-quick-add.js` keeps reusing the old one, so after one add every later one fails with "Not permitted." until the editor is reloaded. Seen on 2026-12-01 as repeated `add_category` token failures in a live site's security log.

- [x] Return a fresh `csrfToken` with every response that consumed the token, including the empty-name and invalid-name errors.
- [x] Have the script store it for the next request.
- [x] Show a message suggesting a reload when the token is invalid or expired, instead of "Not permitted."
- [x] Regression test covering two adds in a row.

## LP-248. Search Inside Post Content on All Posts

**Status:** Complete — pending migration to HISTORY.md at next Release

Posts &rsaquo; All Posts searches titles only ("Search title"), while Pages &rsaquo; All Pages searches title and content. `PostService::paginateForAdmin()` matches `p.title` alone; `PageService::paginateForAdmin()` matches `title` or `content`.

- [x] Make the term filter in `PostService::paginateForAdmin()` match title or content, with two separate placeholders as `PageService` uses.
- [x] Change the field label in `admin/views/posts/all-posts.php` to "Search title & content", matching Pages.
- [x] Check the internal link picker in the post, page, and Download editors, which uses the same filter, and decide whether it should keep matching titles only. Decided: posts stay title-only there (`titleOnly` filter).
- [x] Check the result count and speed on a large number of posts. Measured 2026-12-01 on local MySQL 8.0, 20,000 posts of about 4 KB: about 835 ms for count plus first page, against 48 ms for titles only.
- [x] Tests for a content-only match, combined with the other filters and status tabs.

## LP-249. Handle a Full Database Connection Limit Gracefully

**Status:** Complete — pending migration to HISTORY.md at next Release

When the database user already holds `max_user_connections` connections, `Database::connect()` in `include/bootstrap.php` fails at once and the visitor gets a generic `500` error from `ErrorHandler`. Seen on two live sites with a limit of 20, during short traffic bursts (2026-11-29 and 2026-11-30). This would soften brief spikes; it would not fix a sustained flood or slow requests.

- [x] Retry the connection once after a short wait, only for the connection-limit errors (MySQL/MariaDB 1203 and 1040, plus 1226 when it names `max_user_connections`, which is how a limit set on one account is reported), never for wrong credentials or an unreachable server.
- [x] If it still fails, answer with `503` and a `Retry-After` header and a plain "busy, try again shortly" page, in the form the caller expects for background (JSON) requests.
- [x] Keep logging the underlying cause, and consider limiting repeated identical entries during a burst.
- [x] Check that waiting requests can't make a flood worse by tying up PHP workers; keep the wait short and decide whether it needs a setting. Decided: one 300 ms wait, no setting; any connection failure gets the 503, only limit errors are retried.
- [x] Tests for the retry, the error codes that qualify, and the `503` response.

## LP-250. PHP Support Notice in the Next Release Notes

**Status:** Complete — pending migration to HISTORY.md at next Release

- [x] Keep PHP 8.2 installable, as Lumora Gallery does: the installer and updater minimum stays 8.2.0, and so do the bundled `Requires PHP` headers.
- [x] Remove PHP 8.2 from the test matrix and the test suite's Composer platform.
- [x] Update the supported versions (8.3 to 8.6) in the README, developer docs, changelog, and project instructions.
- [x] Include the following notice in the next release notes:

> Just a quick update on my scripts: since PHP 8.2’s active support wrapped up back on December 31, 2024, and its security support officially ends on December 31, 2026, I’ll be stepping away from testing and supporting PHP 8.2 moving forward.
>
> Recommendation: To keep everything running smoothly and securely, I recommend upgrading to PHP 8.3, 8.4, or 8.5 (for what it’s worth, I’m currently running 8.5 myself!).
>
> Additionally, following the PHP 8.6 launch on November 19, I’ve officially added support for it across my projects!
>
> Thanks for understanding! ✨

## LPP-042. Visitor Stats: refuse an empty GeoIP import and delete the CSV files afterwards

**Status:** Complete — pending migration to HISTORY.md at next Release

Found by reading the code while comparing the GeoIP import with Lumora Fiction's (not reproduced in a running install). `ViewStatsService::importGeoCsvBatch()` ends by calling `finalizeGeoipImport()`, which sorts the `.building` file and renames it over `ranges.bin` without checking that it holds anything, so a pair of files with the expected columns but no usable rows would replace good country data with an empty file and the country breakdown would stop working with no error. Separately, nothing in the plugin deletes `GeoLite2-Country-Blocks-IPv4.csv` and `GeoLite2-Country-Locations-en.csv` from `storage/geoip/` after an import (the only `unlink` is of the `.building` file), so tens of megabytes stay behind until the next upload overwrites them.

- [x] Confirm both behaviours with a test before changing anything
- [x] An import whose finished result holds no ranges is refused with a message saying what was wrong with the file; the existing `ranges.bin`, its range count and its imported date stay as they were, and the empty `.building` file is removed
- [x] After a successful import the two CSV files in `storage/geoip/` are deleted; a failed or unfinished import keeps what it needs to continue, and files the administrator placed elsewhere on the server are never touched
- [x] Documented: the plugin's `README.md` (it currently says the uploaded files are saved to `storage/geoip/`) and `docs/CHANGELOG.md`; the plugin's version is bumped at Release
- [x] Tests: an empty result leaves the old data in use, a good import replaces it and removes the CSV files, a failed batch keeps them, and a source file outside `storage/geoip/` survives

## 1.5.0 (2026-12-07)

## LP-251. Name Backup Downloads After Lumora Press, With Date and Time

**Status:** Complete — pending migration to HISTORY.md at next Release

Backups downloaded from Maintenance &rsaquo; Updates arrive under their on-disk names (`files-{version}-{Ymd-His}.zip` and `db-{version}-{Ymd-His}.sql.gz` or `.sql`), which don't say which application they came from once they sit in a downloads folder.

- [x] Downloaded backup file names start with `LumoraPress` and include the backup's date and time, keeping files and database downloads distinguishable and the correct extension.
- [x] Use the date and time the backup was made, not the time of the download.
- [x] Existing backups keep working: listing, download, restore, delete, and pruning, whether the new name is applied only on download or also on disk. Decided: renamed on download only; names on disk are unchanged.
- [x] Tests for the new names, including both database extensions, and for existing backups.

## LPS-001. Contact Forms: open redirect through the Referer

**Status:** [x] Implemented — 2026-12-07

Found by the first Psalm taint run (LPD-006). When a form has no redirect URL of its own, `ContactFormSubmissionHandler::safeRedirectTarget()` sends the visitor back to the Referer if it "starts with" `home_url('')`. `SiteUrl` strips the trailing slash, so for a site at `https://example.com` a Referer of `https://example.com.attacker.tld/` or `https://example.com@attacker.tld/` passed. A page on such a host could post to any form (the CSRF check fails, which still redirects) and the site would bounce the visitor back to the attacker's page. Unauthenticated, public.

Fix: `ContactFormSubmissionHandler::isOnSite()` requires the site URL to be followed by `/`, `?`, `#` or nothing. Regression test: `Unit/Plugins/ContactForms/ContactFormRedirectTargetTest.php`. Contact Forms needs a patch version bump at the next Release.

## LPS-002. Unvalidated table prefix in the WordPress Importer and Lumora Gallery Shortcodes

**Status:** [x] Implemented — 2026-12-07

Found by the first Psalm taint run (LPD-006). The WordPress Importer's "Table prefix" field (or the `$table_prefix` read from a `wp-config.php`) and the Lumora Gallery Shortcodes connection's "Table prefix" were concatenated into every table name with no character check, unlike core's installer, which already allowed only `[A-Za-z0-9_]`. Only administrators can set either, and the queries run against a database whose credentials the administrator supplies, so this was not a privilege escalation, but it was SQL built from unchecked input, and the Gallery prefix is used on public pages.

Fix: new `Core\Database\TablePrefix` (`isValid()`, `assertValid()`), used by the installer, `WordPressSource` (rejects a bad prefix in its constructor) and the Gallery plugin (rejected on save with an inline error; `GalleryQueryService` and `GallerySettingsService` refuse to query with one, so a bad stored prefix renders nothing rather than failing the page). The pattern ends in `\z`, not `$`, which would also have accepted a trailing newline. Regression tests: `Unit/Core/Database/TablePrefixTest.php`, `Unit/Plugins/WordPressImporter/WordPressSourceTablePrefixTest.php`, `GalleryQueryServiceTest::testAStoredPrefixThatIsNotAPlainIdentifierIsNeverQueried`. WordPress Importer and Lumora Gallery Shortcodes need patch version bumps at the next Release.

## LPS-003. Plugin and theme slugs can contain path segments

**Status:** [x] Implemented — 2026-12-07

Found while triaging the first Psalm taint run (LPD-006). `PluginRegistry::infoFor()` and `ThemeRegistry::infoFor()` accept any slug for which `is_dir("{path}/{slug}")` is true, so a slug such as `../themes/lumora-classic` resolves outside `content/plugins/`. `PluginsController::activatePlugin()` treats a non-null `infoFor()` as "installed", and `PluginManager::load()` then `require`s `{plugins}/{slug}/{slug}.php`; theme preview (`?lp_preview_theme=`) builds template paths from its slug the same way. Every route is limited to administrators (`activate_plugins` / `manage_themes`), who can already upload arbitrary plugin code, so this is defence in depth, not an escalation.

- [x] Reject any slug that is not a single directory name (`basename($slug) === $slug`, no leading dot) in both registries' `infoFor()`, and in `PluginManager::load()`/`PluginUninstaller` before building a path.
- [x] Regression tests for `../`-style slugs on activate, delete, uninstall and theme preview.
- [x] Annotate the slug check for Psalm (`@psalm-taint-escape include`, `file`) so `ThemeRenderer`'s and `PluginManager`'s baselined `TaintedInclude` entries can leave the baseline.

Fix: new `Core\Filesystem\DirectoryName` (`isValid()`, `assertValid()`): not empty, no leading dot, no `/`, `\` or NUL byte, and nothing stricter, since a hand-uploaded plugin or theme folder may use any other name. Used by both registries' `infoFor()` and `documentContent()` (an invalid slug counts as not installed), `PluginManager` (counts as missing), `ThemeRenderer::hasTheme()`/`setActiveTheme()` (throws, and `ThemeBoot` falls back to Lumora Classic), `PluginInstaller`/`ThemeInstaller` `delete()` and `update()`, and `PluginUninstaller` (which already had a stricter regex). Activation, deletion and theme preview all go through `infoFor()` first. The regression test, `Unit/Core/ExtensionSlugTraversalTest.php`, fails on all five cases against the old code; the two delete cases there really did remove a folder next to `content/plugins`/`content/themes`. Plus `Unit/Core/Filesystem/DirectoryNameTest.php`. Psalm: `TaintedInclude` dropped from 14 to 3 (two false positives left: admin view paths limited to menu keys, and the update token's 32-hex check), the baseline from 1105 to 1062 entries. Checked on the dev install: Plugins and Themes screens render, `?confirm_delete=../themes` and `?lp_preview_theme=../plugins` are ignored.

## 1.6.0 (2026-12-11)

## LP-252. All-Digit Menu IDs Lose the Menu

**Status:** Complete — pending migration to HISTORY.md at next Release

A menu ID was six random bytes in hex. When all twelve characters were digits (about 1 in 280), PHP turned the array key into an integer and `include/bootstrap.php` skipped the menu. Found through an intermittent `ContentExportServiceTest` failure on PHP 8.6.

- [x] New menu and menu item IDs always start with a letter
- [x] Menus already saved with an all-digit ID load again and keep their location
- [x] Regression tests

## LPP-043. Crosspost (Tumblr first)

**Status:** Complete — pending migration to HISTORY.md at next Release

**2026-12-11:** built as `content/plugins/crosspost/` (0.1.0) with the `post_editor_panels` / `post_editor_action` hooks and migration 0091. Tested with the Tumblr API stubbed; Confirmed working against real Tumblr from a live site the same day. From a `localhost` install, connecting works but sending returns a bare 400.

## Goal

A bundled, optional plugin that sends a published post to another service when the author asks for it. Tumblr is the first service; the plugin is built so X, Mastodon and others can be added later without reworking it. Strictly on demand: publishing, updating or scheduling a post never sends anything anywhere by itself.

### Service Framework

- [x] A common interface each service implements: connect and disconnect, its own settings, send, update where the service allows it, and what it supports (title, full HTML, images, tags, drafts, character limit)
- [x] Services register through a filter, so a later one (bundled or from another plugin) needs no change to the core of Crosspost
- [x] Shared code, not per service: permissions, CSRF, token storage, sent-record per post and service, duplicate warning, error logging
- [x] Settings screen and post editor list whatever services are registered
- [x] Short-post support in the shared content preparation (excerpt plus link, trimmed to the service's limit), for services like X and Mastodon
- [x] Per-account details kept flexible (e.g. Mastodon needs a server address; Tumblr needs a blog choice)

### Tumblr: Connection

- [x] Settings screen to connect a Tumblr account using an app the site owner registers with Tumblr (no shared Lumora Press credentials)
- [x] Choose which of the account's blogs receives crossposts
- [x] Tokens stored securely and never shown again; Disconnect button
- [x] Only users allowed to publish the post can crosspost it, with CSRF protection

### Tumblr: Crossposting

- [x] "Crosspost to Tumblr" action in the post editor, available for published, publicly visible posts only
- [x] Choose full post or excerpt, with a link back to the original either way
- [x] Title, content, images and tags carried over (Markdown and HTML posts both converted correctly)
- [x] Choose to publish immediately or save as a Tumblr draft or queue entry
- [x] Record the Tumblr link and date on the post and show them in the editor
- [x] Crossposting an already-sent post warns first, then offers updating the existing Tumblr post or creating a new one
- [x] Clear error message when Tumblr rejects the request or is unreachable; details logged, post left unaffected

### Documentation & Tests

- [x] Plugin README, including how to register the Tumblr app
- [x] How to add a service, in `docs/DEVELOPER-APIS.md`
- [x] Note in `docs/THIRD-PARTY.md` about the data sent to Tumblr
- [x] Unit and integration tests with the Tumblr API stubbed, plus a fake second service to prove the framework is not Tumblr-shaped

### Notes

X, Mastodon and other services are out of scope for this ticket; each gets its own ticket when wanted. Before finalizing the interface, check what Mastodon and X would need from it (X's API access terms and pricing especially).

Check Tumblr's current API documentation (authentication method, post format, rate limits) before designing the client. Also check whether the post editor already has a hook a plugin can use to add the action and show its status; if not, add one to core.

## LPP-044. Crosspost: Custom Tumblr Tags

**Status:** Complete — pending migration to HISTORY.md at next Release

## Goal

Let the author add tags to a Tumblr crosspost that are meant for Tumblr only, without adding them to the post on the site. Today the crosspost carries just the post's own tags.

- [x] Tags field in the Tumblr part of the Crosspost panel, comma-separated
- [x] Sent together with the post's own tags, without duplicates
- [x] Option to leave the post's own tags out of a send
- [x] The tags used are remembered per post and filled in again when updating or posting again
- [x] Optional default tags on Settings › Crosspost, added to every send
- [x] The field is offered only for services that support tags, so later services can reuse it
- [x] Unit tests and plugin README


## 1.7.0 (2026-12-24)

## LP-253. Reconnect When MySQL Drops a Connection Mid-Request

**Status:** Complete — pending migration to HISTORY.md at next Release

On a shared host, MySQL can kill an open connection partway through a request (error 2006 "server has gone away", or 2013 "lost connection"). `Database` opens one connection per request and never reconnects, so the rest of the request fails, and `DatabaseSessionHandler::write()` can't save the session at shutdown. PHP then raises its own `session_write_close()` warning, which lands in the error log as a second entry for the same incident. Seen on a live site on 2026-12-15 alongside `Too many connections` and `Connection refused` entries from the host. A second site on 2026-12-21 logged 2006 while opening the connection (three processes in the same second), which `openWithRetry()` throws immediately because it only retries on 1040/1203.

- [x] Opening a connection also retries once on 2006 ("gone away" while reading the greeting packet) and 2002 (refused), not only on the connection-limit errors
- [x] `Database` reconnects once and retries when a query fails with 2006 or 2013 outside a transaction
- [x] A session write that hits a dropped connection succeeds on the retry, so visitors stay logged in
- [x] Only one entry reaches the error log when a database failure also makes the session write fail — the follow-on `session_write_close()` warning is dropped once a database error has been logged in the same request
- [x] Regression tests

**2026-12-22:** `Database::query()` reopens the connection once on error 2006 (any statement) or 2013 (reads only, since a write may already have run), and never inside a transaction. `openWithRetry()` now also retries 2002, 2006 and 2013, which moved 2002 out of the "not retried" test. Verified against MariaDB by killing a live connection.

## LP-254. Fewer Database Queries Per Public Page

**Status:** Complete — pending migration to HISTORY.md at next Release

A homepage costs about 122 queries and a single post about 131 on the dev install, several times what a comparable WordPress page needs. The sidebar's category widget looks up each category and its ancestors one at a time (`CoreWidgets::renderNestedList` → `category_permalink` → `CategoryService::ancestors` → `findById`), the pattern in the stack trace from a live site's connection errors on 2026-12-15. Posts are never served from the LiteSpeed cache, so every post view holds a database connection for all of those queries, and on a shared host a crawl can fill the connection limit.

- [x] Count and record the queries behind a homepage and a post page, grouped by what issues them — on a site with 110 categories 103 of a homepage's 118 queries were one `SELECT * FROM categories WHERE id` per category; the rest were constants (options, session, listing, tags, counts)
- [x] Category and tag URLs in widgets and templates are built from data loaded once per request, not one lookup per item
- [x] Other repeated per-item lookups found in that count (menus, widgets, comment authors) are batched or loaded once — none left; what remains per page is a fixed set (two featured-image lookups, one user lookup)
- [x] A post page makes fewer than half as many queries as before, measured the same way
- [x] Regression tests

**2026-12-22:** `CategoryService::findById()` now loads the whole categories table on its second distinct miss, so a request that resolves many categories (the sidebar widget, hierarchical category URLs) costs one extra query instead of one per category. On the dev install (110 categories) the homepage went from 118 to 17 queries and a post page from about 131 to 19. Tag URLs are built from the slug and never queried per item.

## LP-255. Cache Single Posts for Guests

**Status:** Complete — pending migration to HISTORY.md at next Release

`SiteController::singlePost()` never called `markCacheableForGuests()`, and posts were sent with `Cache-Control: no-store`, so LiteSpeed never cached them even though homepages, archives and pages were cached. Posts are the pages crawlers and visitors hit most. The blocker was the comment form's per-session CSRF token, which cannot be shared between visitors.

- [x] Decide how the comment form gets its token on a cached post page, without making visitors' comments fail — decided 2026-12-22: a guest's form is an empty shell and `assets/js/comments.js` fetches the session token, a fresh signed timestamp and the saved commenter details from `POST /comment-tokens`; visitors without JavaScript can't comment and are told so
- [x] A guest's post page is marked cacheable with the post's tag, and is purged when the post or its comments change
- [x] Posts a guest cannot see and previews are never cached (visibility is Public or Private only, so there is no password-protected case); a post set to unpublish later is never cached past that time
- [x] Administrators can switch post caching off on Settings › Cache, like the other page kinds
- [x] The Visitor Stats plugin counts a view with a script on the post page, so cached posts are still counted, through a new `register_routes` action for plugin endpoints
- [x] Regression tests

Guests still receive a session cookie on an uncached post response, as they do on the homepage, which LiteSpeed already caches: the stored copy carries no cookie, so nothing about it needed to change. Making sessions start lazily for guests is a separate piece of work.

At the next Release, set Visitor Stats' `Requires at least:` to the release version, since its beacon needs the `register_routes` action and `assets/js/post-view-beacon.js` from core.

## LP-256. Admin Search

**Status:** Complete — pending migration to HISTORY.md at next Release

The admin now has many screens, settings tabs and plugin pages, and finding one means remembering which menu it lives under. A search box in the admin header lets an administrator type a few letters and jump straight to a screen or setting. It searches the admin itself (screens, settings sections, plugin pages), not site content, which Posts › All Posts and Pages › All Pages already search.

- [x] A search field in the admin header, reachable by keyboard (a `/` shortcut when no field has focus), with a visible label and no mouse-only controls
- [x] Results list matching screens and settings sections, grouped by parent menu, each linking straight to its page
- [x] The index is built from the admin menu registry and a short keyword list per screen, so bundled-plugin and plugin-registered screens appear without extra work
- [x] Only screens the current user has the capability to open are searched or shown
- [x] Works without JavaScript through a plain GET results page, with a small script on top for live filtering and arrow-key selection
- [x] Plugins can add their own searchable entries through a filter
- [x] Styled with the core admin classes, including dark mode, and the bundled plugin screens need no changes
- [x] Regression tests

Implemented 2026-12-22: `AdminSearchService` indexes the `$menu` array in `admin/index.php` (children of hidden entries too, first entry per route wins), the header embeds the user's allowed entries as JSON for `admin-search.js`, and `admin/views/admin-search.php` is the no-JavaScript results page at `/admin/admin-search?q=`. Settings sections inside one screen (panels on a single page) are not indexed, only screens and tabs that have their own route. Dark mode comes from the `--lp-admin-*` tokens.

## LP-257. Lumora Classic Ships Its Own Fonts

**Status:** Complete — pending migration to HISTORY.md at next Release

Lumora Classic loads Lora and Playfair Display from Google Fonts (`functions.php`, through the `font_stylesheet_urls` filter), so every visitor's browser contacts Google unless the administrator has downloaded the fonts on Settings › Performance › Speed. The theme should include the font files it needs and work with no third-party request out of the box. Both families are licensed under the SIL Open Font License, which allows bundling. The custom themes get the same change under LP-CUSTOM-010.

- [x] Download the Lora (regular and italic, weights 400–700) and Playfair Display (weights 500–800) variable woff2 files, with Latin and Latin Extended subsets, into `content/themes/lumora-classic/assets/fonts/`
- [x] Add the OFL license text for each family next to its files
- [x] `@font-face` rules for them in a new `fonts.css` (so the "Load theme fonts" option can skip it), with a `font-display` value, using relative URLs so they work from any install path
- [x] The Google Fonts URL for these two families is removed from `functions.php`; the "Google Fonts URL" theme option for an administrator's own extra fonts keeps working
- [x] The "Load theme fonts" theme option still switches the bundled fonts off for a site that prefers system fonts
- [x] The body font is preloaded from the theme, and Settings › Performance › Speed's local-hosting controls still behave sensibly now that the theme's own fonts no longer pass through them
- [x] A page with default settings makes no request to `fonts.googleapis.com` or `fonts.gstatic.com`, checked in the browser
- [x] The release package size change is noted, and `docs/THEME-DEVELOPMENT.md` and the theme's README describe how a theme bundles fonts
- [x] Regression tests

Implemented 2026-12-22: six woff2 files (Latin and Latin Extended; Lora regular and italic, Playfair Display) in `content/themes/lumora-classic/assets/fonts/` with both OFL texts, declared in `fonts.css` and linked from `header.php` with a preload for the body font. The preload URL drops the `?v=` cache-buster so it matches the URL `fonts.css` requests. Verified in the browser: no request to Google, each file downloads once. Settings › Performance › Speed now lists only an administrator's own extra Google Fonts URL for local hosting. Vietnamese and Cyrillic subsets are not bundled, so those characters fall back to Georgia. Lumora Classic's `Version:` is left for the Release to bump.

## LPP-045. Page Cache

**Status:** Complete — pending migration to HISTORY.md at next Release

## Goal

A bundled-but-optional plugin that stores guest page views as static files and serves them before Lumora Press connects to the database, for hosts without LiteSpeed (plain Apache or nginx shared hosting). It also keeps cached pages online during a MySQL outage or connection-limit spike, which the live-site errors of 2026-12-15 and 2026-12-21 showed is a real failure on shared hosts. The plugin stores only pages that core already marks cacheable for guests, so it depends on LP-255 for single posts.

Plugins load after `Database::connect()`, so a normal plugin cannot answer a request early enough. Core needs a small drop-in hook that runs before the database connects, in the style of WordPress's `advanced-cache.php`, and the plugin uses it. Purging on change goes through the existing cache driver interface.

- [x] Core: an early-serve hook that runs before the database connects, with a drop-in file the plugin installs and removes on activate and deactivate
- [x] Core: the hook is skipped for logged-in visitors, form submissions, previews, and anything not marked cacheable
- [x] Stores a guest page as a file under `storage/cache/` and serves it with the right headers and a `304` when the browser's copy is current
- [x] Registers a cache driver so existing purge calls clear stored pages when a post, page, comment, category, tag, or menu changes
- [x] Respects the per-page-type switches on Settings › Cache and a cache lifetime setting
- [x] A Clear Cache button, and a size limit with oldest-first cleanup
- [x] Never serves a page to a visitor who has a login or comment-author cookie
- [x] Cached pages still load when the database is unreachable
- [x] Documentation in the plugin's README
- [x] Regression tests

**2026-12-22:** Core runs `storage/cache/early-serve.php` from `index.php` before bootstrap; the plugin writes it on any load that finds it missing and removes it on deactivation. A `lp_logged_in` flag cookie (set by `Auth::login()`, cleared by `logout()`) lets the early server step aside for signed-in visitors, alongside the remember-me and commenter cookies. Pages are stored through a new `cache_response_ready` action. The Clear Cache button, lifetime and per-type switches are the existing Settings › Cache ones; the size limit is the `page_cache_max_mb` option (default 256) with no screen of its own. The plugin's `Requires at least:` is 1.7.0, so Release must make sure the release is that version or change the line.

------

## LP-259. Send a UTF-8 charset for CSS and JS from the root `.htaccess`

**Status:** Complete — pending migration to HISTORY.md at next Release

Opening a theme or plugin stylesheet directly in a browser can show characters such as `—` as `â€”`, because the server sends `text/css` with no charset and the browser guesses from the first kilobyte. Gallery fixed this with one rule in its shipped root `.htaccess`. Press currently carries the same rule twice, appended to `content/themes/.htaccess` and `content/plugins/.htaccess`. Move it to the root `.htaccess` so it is stated once and also covers `admin/` and `install/`.

The rule that worked on the xenacentral.com host (LiteSpeed): `AddCharset UTF-8 .css .js` inside `<IfModule mod_mime.c>` did not take effect there, but setting `Content-Type` through `mod_headers` did.

- [x] Check how the updater and the release ZIP treat the root `.htaccess` (replaced, merged or left alone), and what happens to a site owner's own edits to it
- [x] Add the `mod_headers` block for `.css` and `.js` to the shipped root `.htaccess`, and remove the copies from `content/themes/.htaccess` and `content/plugins/.htaccess`
- [x] Check the root rule reaches CSS and JS served from `content/`, `admin/` and `install/` (response `Content-Type` ends in `charset=UTF-8`)
- [x] Confirm it does not change the type of anything else (uploads, feeds, sitemaps)
- [x] Changelog entry and a test that the shipped root `.htaccess` carries the rule

**2026-12-24:** The root `.htaccess` is a core path, so every update replaces it (a site owner's own edits are overwritten, with the usual "modified core file" warning). `content/themes/.htaccess` and `content/plugins/.htaccess` are not core paths, so updates never refreshed them, which is a further reason for the move. Checked in a throwaway Apache 2.4 container with `mod_headers`: CSS and JS under `content/`, `admin/` and `install/` answer with `charset=UTF-8`, while XML and PNG keep their own types. The dev install's Apache has `mod_headers` disabled, so the rule is skipped there (the `IfModule` guard makes that harmless); enabling it needs `sudo a2enmod headers`.

## 1.8.0 (2027-01-01)

## LP-260. Render Markdown in Theme and Plugin READMEs in the Admin

**Status:** Complete — pending migration to HISTORY.md at next Release

"View README" on Appearance › Themes and on the Plugins screen shows the file as raw text inside a `<pre>` block, so headings, lists, links, and code fences appear as Markdown source. Render it as formatted HTML instead. A theme's or plugin's README comes from a third-party package, so the output must be treated as untrusted.

- [x] A `.md` README in the theme details panel is rendered as formatted HTML, using the existing `MarkdownParser` rather than a new library.
- [x] A `.md` README in the plugin details panel is rendered the same way, through the same shared code.
- [x] The rendered output is sanitized: no scripts, event handlers, or unsafe link schemes can reach the admin page from a theme's or plugin's README.
- [x] Plain `README` and `README.txt` files stay preformatted text.
- [x] Headings, lists, tables, code blocks, and images are styled to fit the details panel, including in the dark admin theme, without breaking the page's heading order or layout.

## LP-261. Site Domain in Backup Download File Names

**Status:** Complete — pending migration to HISTORY.md at next Release

Backups downloaded from Maintenance › Updates are named `LumoraPress-files-{version}-{Ymd-His}.zip` (and `LumoraPress-db-…` for the database half), so downloads from several sites can't be told apart. Add the site's domain to the downloaded name, for example `LumoraPress-example.com-files-1.7.0-20261224-120000.zip`.

- [x] The downloaded files backup name includes the domain, taken from the configured site URL (not the request's `Host` header).
- [x] The database half of the pair is named the same way, so the two still match.
- [x] The domain is reduced to safe file name characters (no scheme, port, or path), and the name falls back to the current form when no domain can be read.
- [x] A site installed in a subdirectory gets a name that is still distinct from another site on the same domain.
- [x] Names on disk are unchanged, so listing, restore, delete, and pruning of existing backups keep working.

## LP-262. Remove the Wrong Home Page URL From Bundled Plugins

**Status:** Complete — pending migration to HISTORY.md at next Release

Every bundled plugin declares `Plugin URI` and `Author URI` on `lumorapress.org`, which is not the project's address. The Plugins screen shows the first as "Homepage" and links the author name to the second. Remove both rather than replace them.

- [x] No bundled plugin header declares a `Plugin URI` or `Author URI`.
- [x] A test keeps the wrong domain out of the bundled plugins.
- [x] The Plugins screen details panel shows no "Homepage" row and an unlinked author name.

## LP-263. Require PHP 8.3 or Newer

**Status:** Complete — pending migration to HISTORY.md at next Release

PHP 8.2's security support ended on 31 December 2026 and it is no longer tested, but the installer and updater still accept it. Make 8.3.0 the enforced minimum.

- [x] The installer and Maintenance › Updates require PHP 8.3.0, from one shared constant.
- [x] `version.php` declares `requires_php`, so the updater on an existing 8.2 site refuses the new release before changing any files.
- [x] Every bundled plugin declares `Requires PHP: 8.3`.
- [x] Tests cover the new minimum and keep `version.php` in step with it (written; to be run with the Release).
- [x] README, changelog and project instructions state 8.3 as the required minimum.
