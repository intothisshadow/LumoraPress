# Visitor & Post View Statistics

A local, privacy-respecting page-view counter for the Dashboard, with optional country/referrer/browser/device breakdowns — the kind of "X views today, most-viewed posts this week" panel classic WordPress dashboards commonly showed via a simple stats plugin, not a full analytics platform.

## What it does

- Counts a "view" once per guest (logged-out) visit to a single post, using a small script on the post page, so views are counted even when the page comes from the page cache. A visitor whose browser blocks scripts isn't counted. An already-logged-in visitor — including you, previewing your own post — never counts.
- Never counts crawlers and bots: search-engine and social-preview crawlers, scrapers, uptime monitors, command-line HTTP clients, headless browsers and requests with no browser identification are skipped. The list covers bots that identify themselves, so a crawler that pretends to be a browser can still be counted.
- Shows a "Site Visitors" panel on the Dashboard: today / this week / this month / all-time totals, a 30-day trend line, plus a Most Viewed (7 days) list.
- Adds a **Views** column to **Posts → All Posts** with each post's all-time total.
- Adds a full **Visitor Stats → Stats** report page: the same totals, a Views Over Time chart you can switch between 7/30/90-day ranges, and Top Posts/Top Referrers/Top Countries/Browser/Device breakdowns for whichever range is selected.
- Optionally breaks those views down by country, referring domain, browser, and device type.
- Off by default. Activating this plugin does not start collecting data on its own — turn on **Visitor Stats → Settings → Track post views** first.

## What it never does

- No outbound network request of any kind, including for country lookups (see "Country breakdown" below).
- No cookies, no sessions, no unique-visitor tracking.
- No raw IP address is ever stored — only used in-memory, for the one-shot country lookup, then discarded.
- No raw User-Agent string is ever stored — only two resolved buckets (browser family, device type).
- No full referrer URL is ever stored — only the referring domain, and only for external referrers (this site's own domain doesn't count as a "referrer").
- Every table this plugin creates stores day-level aggregate counts only. No row anywhere corresponds to one visitor or one request, so no query against this data can reconstruct what any individual visitor did.
- No "who's online right now" view. That would require tracking individual visitor sessions, which this plugin deliberately never does.

## Country breakdown (optional)

Resolving a visitor's country needs a geo-IP database. This plugin does **not** bundle one — MaxMind's GeoLite2 data requires a free account, and redistributing it is the account holder's own choice to make, not something to ship pre-loaded.

To enable it:

1. Create a free account at [maxmind.com/en/geolite2/signup](https://www.maxmind.com/en/geolite2/signup).
2. Download **GeoLite2 Country**, in the **CSV** format (not the `.mmdb` binary format).
3. Upload that `.zip` file directly at **Visitor Stats → Settings** — no need to unzip it yourself; this plugin pulls the two files it needs (`GeoLite2-Country-Blocks-IPv4.csv` and `GeoLite2-Country-Locations-en.csv`) straight out of it. A pair of already-unzipped CSV files also works, via the "upload the two CSV files separately" option on the same form.

The ZIP is usually 5–10MB, but the unzipped Blocks CSV alone is often 20MB+ — if your host's PHP upload limit or request timeout is too low for a browser upload to succeed, use the "Or Import From A Server Path" option on that same screen instead: upload the file to the server via FTP/SFTP (the `.zip`, or a directory with the two already-extracted CSVs, exact original filenames), then enter that path.

This plugin parses both files once and loads a compact network-range-to-country lookup into a sorted flat file (`storage/geoip/ranges.bin`, outside the web root) rather than your database — it can be a few hundred thousand ranges, and keeping that out of the database means it never bloats a database backup or export. The two CSV files are copied into `storage/geoip/` while the import runs and deleted from there once it succeeds, so re-importing later means uploading or pointing at a download again. Files you placed anywhere else on the server are left alone. An import that finds no usable country ranges is refused with a message saying why, and the country data you already had stays in use. If you never do this, the country breakdown simply stays empty — every other breakdown works fine without it.

The Blocks CSV can be a few hundred thousand rows, so the actual import runs in batches across several requests rather than one long request — after you upload or point at the files, the page shows a running "N ranges loaded so far…" status and advances itself automatically (JavaScript) until it finishes; with JavaScript disabled, click "Continue Import" to advance one batch at a time instead. Leave the page open until it redirects to the finished state.

If you're upgrading from an older Lumora Press version, this plugin's country data used to live in a database table instead — that table is dropped automatically on upgrade, and the country breakdown will show "Not installed" again afterward until you re-import the same GeoLite2 ZIP/CSVs once more.

If you already uploaded the ZIP to this server via FTP/SFTP, "Discover GeoLite2 Download" checks next to this install and one level into its sibling directories for a `GeoLite2*.zip` and fills the path field for you — a convenience only, since (unlike this app's other "Discover" controls) there's no fixed install layout to key off, only the filename MaxMind's own download uses.

v1 only resolves IPv4 addresses; an IPv6 visitor's view doesn't get a country.

MaxMind revises GeoLite2 periodically as IP address allocations shift, but this plugin never checks for a newer release on its own (no outbound request, ever). Settings shows when the current data was imported, and once it's over 6 months old, both Settings and the admin sidebar (visible on every screen, for an administrator) show a reminder to download and re-import a fresh copy — it's just a local age check against the last import, not a real check against MaxMind.

GeoLite2 data is © MaxMind, used under MaxMind's own GeoLite2 End User License Agreement — see MaxMind's site for current terms. This plugin only reads whatever file you provide from your own MaxMind account; it does not distribute MaxMind's data itself.

## Settings

| Setting | Description |
| --- | --- |
| Track post views | Master toggle. Off by default. Also gates every breakdown below — there's no separate opt-out for those alone. |
| Show total views in the Statistics widget | Optional. Adds an all-time "Views" line to the public Statistics widget. Off by default, since it makes your traffic figure visible to every visitor. Pages that are served from the page cache may show an older number until the cache refreshes. |
| GeoLite2 CSV upload | Optional. See "Country breakdown" above. |

## Deleting this plugin

Deactivating or updating the plugin never removes anything. Deleting it removes its files, and keeps its data unless you tick **Also delete this plugin's data** on the confirmation screen. That erases, permanently: all recorded post views and visitor statistics, the imported country data, and its settings.

Back up first: make a database backup first. It doesn’t include the imported country data, which can be imported again.
