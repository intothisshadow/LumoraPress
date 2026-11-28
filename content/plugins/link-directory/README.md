# Link Directory

An admin-organized directory of links to other sites — the kind of "link directory"/webring listing page classic fan and hobby sites commonly ran, built as its own plugin.

## What this plugin does

- **Link Directory → All Links**: a real list table — ID, Title, URL, Category, Status, and Date columns — with a category filter, a title/URL search, sortable columns, Live/Trash status tabs, bulk actions, and pagination, the same conventions the Posts/Pages/Downloads list screens use.
- **Link Directory → Add New**: add a new entry — a title, external URL, category, optional thumbnail image, optional 100×50 link button, and description. The Description field uses the same Plain/Markdown/HTML format choice posts and pages use. A category (with an optional parent, for sub-categories) can also be created inline from the same screen. The same screen doubles as the editor for an existing entry.
- **Link Directory → Categories**: manage top-level categories and sub-categories — rename, re-parent, merge one category into another, and Trash/Restore/permanently delete, the same lifecycle Downloads' own Categories screen uses. Each row shows a ready-to-copy `[lumora_link_directory category_id="…"]` shortcode.
- **Link Directory → Shortcodes**: reference docs for `[lumora_link_directory]`, with real examples built from the site's own categories.
- **Link Directory → Export / Import**: download every category and link as one JSON file (a backup, or to copy the whole directory to a different Lumora Press install), or upload one to add its categories/links here. Importing never changes or removes anything already on the site — every category/link in the file is added as new, so importing the same file twice creates duplicates. Each link's thumbnail and link button travel inside the file (images over 5 MB are left out, so the file can be large if you have many) and are added to the Media Library on the importing site; an image shared by several links is added once, and a file that isn't a supported image is skipped, with a note after the import.
- **Link buttons**: the classic 100×50 badge other sites trade for linking. Choose one from the Media Manager (or upload one) on a link's Add/Edit screen, where it previews at its real size. Any image is accepted and it's never cropped or resized on disk: it's shown at 100×50 pixels, so an image of another size is scaled, and the screen warns you when that would look stretched. Remove it to go back to a link with no button. Use `[lumora_link_directory buttons="1"]` to show each link's button above its title on the directory page (the shortcode picker has a "Show link buttons" checkbox for it).
- **Links widget**: Appearance → Widgets → **Links**, for any sidebar or footer area. Set a title, a category (or all), how many links to show (up to 100), the order (alphabetical, newest first, or random), and the display: plain text links, or a wrapping row of 100×50 buttons. In button mode a link without a button shows its title in a same-sized tile, so a mixed row still looks even. Trashed links never appear.
- **Trash**: moving an entry to Trash hides it from public shortcode output and the admin list's default view; restore it from the Trash tab, or permanently delete it from there once you're sure.
- **Duplicate**: clones an entry's title/URL/description/category/thumbnail/link button as a new entry.
- `[lumora_link_directory]` with no attributes lists every category (and sub-category) with its own link count — click a category's name to browse into its own links (and any sub-categories) right there on the same page, with a link back to the full list; no separate page per category needed for this common case. `[lumora_link_directory category="Category Name"]` (or `category_id="13"`, which wins if both are given) pins the shortcode to one category's own links instead — title, thumbnail, description, and a clickable URL for each — the same way it always has, for a site that wants a category on its own dedicated page. `[lumora_link_directory link_id="7"]` shows a single entry by its exact ID. Trashed entries never appear in any of these.

## Notes

- A link's URL is a plain external address — unlike Downloads' URL-type entries, it doesn't route through the Redirects system, so there's no click-hit counting.
- A thumbnail or link button is an ordinary Media Library image; removing it from an entry, or deleting the entry itself, never deletes the underlying Media item, the same convention Downloads' own thumbnail field uses.
- Every link — the title and the URL shown beneath it — opens in a new tab.

## Deleting this plugin

Deactivating or updating the plugin never removes anything. Deleting it removes its files, and keeps its data unless you tick **Also delete this plugin's data** on the confirmation screen. That erases, permanently: all links and link categories. Images in the Media Library are kept.

Back up first: activate Link Directory and use Link Directory › Export / Import.
