# Page Cache

Stores the pages your visitors see as files and serves them before Lumora Press connects to the database. It is meant for hosts without LiteSpeed, such as plain Apache or nginx shared hosting, where every visit otherwise runs dozens of database queries.

It also keeps your site online when the database is not: a stored page still loads while MySQL is down or the host has run out of connections.

## Turning it on

Activate the plugin on the Plugins screen. Nothing else is needed. Under **Settings › Performance › Cache** the Cache driver stays on "Automatic", which picks Page Cache when LiteSpeed is not available.

## What gets cached

Only pages that Lumora Press already marks as cacheable for visitors: the home page, single posts and pages, archives, and feeds, each switchable on the Cache settings screen. The cache lifetime and the list of excluded paths on that screen apply too.

A page is never stored or served for:

- Signed-in users, and anyone with a "remember me" login.
- Visitors who have left a comment before. Their details prefill the comment form, so they always get a live page.
- Form submissions, search results, previews and any address with a query string (`?...`).
- Private, draft and password-protected content.

## Staying current

Saving a post or page, approving a comment, or changing a category, tag or menu removes the affected stored pages immediately. You can also clear everything with **Purge all** on **Settings › Performance › Cache**, or drop one page by its address.

If you switch HTTP caching off on that screen, stored pages are not served after they expire, but they are not removed until you press **Purge all**. Do that when you turn caching off on purpose.

## Size limit

Stored pages are kept under 256 MB. Expired pages are removed first, then the oldest ones. The Cache screen shows how many pages are stored and how much space they use.

## Deactivating and removing

Deactivating the plugin clears every stored page and removes the file that serves them. Deleting it with data removal chosen also removes the cache folder.
