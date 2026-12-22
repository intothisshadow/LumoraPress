# Developer APIs

A reference for extending Lumora Press: the hook system, every hook and filter core actually fires, plugin file structure and lifecycle, and where to look for the service-layer classes a plugin's own code can call.

For the theme-author-facing template-tag API (rendering posts, pages, media, comments, widgets, menus), see [`THEME-DEVELOPMENT.md`](THEME-DEVELOPMENT.md) instead. Plugin authors will likely need both documents — a plugin that adds theme-visible behavior (an icon shortcode, an embed provider) still hooks into the same `content_html`/`head_assets` conventions theme authors rely on.

**Keep this document current.** Whenever a hook/filter is added, changed, or removed (any `do_action()`/`apply_filters()` call site), or the plugin loading/lifecycle mechanism changes, update this file in the same change — see `CLAUDE.md`'s "After Every Code Change" rule. This is reference material, not a changelog: document the API as it exists right now, not a history of how it got there.

## The hook system

Classic WordPress-style, implemented in [`LumoraPress\Core\Hooks\HookManager`](../app/Core/Hooks/HookManager.php) and exposed procedurally via four global functions ([`include/hooks.php`](../include/hooks.php)):

```php
add_action(string $hook, callable $callback, int $priority = 10): void;
do_action(string $hook, mixed ...$args): void;

add_filter(string $hook, callable $callback, int $priority = 10): void;
apply_filters(string $hook, mixed $value, mixed ...$args): mixed;
```

- **Actions** run every registered callback for `$hook`, in ascending priority order (lower runs first), then within a priority in registration order. No return value — an action can't short-circuit or transform anything.
- **Filters** thread a value through every registered callback: `$value = $callback($value, ...$args)`, in the same priority order. Each callback must return the (possibly unchanged) value. Calling `apply_filters()` with nothing registered is a safe no-op passthrough of `$value`.
- **There is no `remove_action()`/`remove_filter()`.** Once registered, a callback cannot be unregistered. Design accordingly — don't register a callback expecting to conditionally remove it later.
- **No introspection helpers exist** — no `current_filter()`, `did_action()`, or callback counts. If you need to know whether a hook already fired, track that yourself.

A single shared `HookManager` instance backs both the procedural functions above and every core service's own internal `$this->hooks?->doAction(...)` calls — the effect is identical either way; the nullable `?HookManager` on some services just means hooks can legitimately be absent in a context with no hook manager wired up (tests, mainly), not that a plugin's registered callback is treated differently.

## Hooks & filters reference

Every hook/filter core actually fires, grouped by area. "Fires in" points to the real call site so you can confirm current behavior rather than trusting this table blindly if something seems off.

### Post lifecycle

| Name | Type | Args | Fires in |
|---|---|---|---|
| `post_saved` | action | `Post $post, ?Post $previous = null` | [`PostService`](../app/Services/PostService.php): `create()`, `update()`, `updateSeo()` (if changed), `setStatus()` (if changed). Fires on every save path, not just full create/update. `$previous` is the post as it was before `update()` or `setStatus()`, so a listener can tell a publish from an unpublish; it is `null` from `create()`, and `updateSeo()` passes the post itself, since only its SEO fields changed. |
| `post_deleted` | action | `int $id` | `PostService::trash()` (soft-delete) **and** `delete()` (permanent). Both fire the same event name — a listener can't tell "moved to Trash" from "permanently removed" from the hook alone. `restore()` fires nothing at all. |
| `single_post_viewed` | action | `Post $post, bool $isGuest` | `SiteController::singlePost()`, each time the post page is rendered, after the post is resolved and visibility-checked, before rendering. It does not fire for a page served from a shared cache, so don't count views here: add a script to the page instead (the Visitor & Post View Statistics plugin does). A no-op unless something listens — core carries no view-tracking logic of its own. `$isGuest` is `!$this->auth->check()`, the same idiom `markCacheableForGuests()` uses. The Visitor & Post View Statistics plugin (LPP-014) is this hook's first listener. |

### Page lifecycle

Mirrors Post lifecycle exactly, including the same ambiguity:

| Name | Type | Args | Fires in |
|---|---|---|---|
| `page_saved` | action | `Page $page, ?Page $previous = null` | [`PageService`](../app/Services/PageService.php): `create()`, `update()`, `updateSeo()` (if changed), `setStatus()` (if changed). `$previous` is the page as it was before `update()` or `setStatus()`, `null` from `create()`, and the page itself from `updateSeo()`. |
| `page_deleted` | action | `int $id` | `PageService::trash()` **and** `delete()` (permanent) — same both-mean-the-same-hook caveat as posts. `restore()` fires nothing. A permanent delete also removes the page's comments, the same as a post's. |

### Comment lifecycle

| Name | Type | Args | Fires in |
|---|---|---|---|
| `comment_posted` | action | `Comment $comment` | [`SiteController`](../app/Controllers/SiteController.php)`::submitComment()` and `::submitPageComment()` — the two front-end comment-form handlers, after the comment is saved, before notification dispatch — and [`CommentReplyService`](../app/Services/CommentReplyService.php)`::reply()`, when a moderator replies from the admin Comments screen (the reply is already Approved and its `userId` is the moderator's; `$_POST` holds the admin's reply form, not a comment form, so don't rely on front-end form fields there). |
| `comment_status_changed` | action | `Comment $comment` (reloaded, new status), `?CommentStatus $previousStatus` | `CommentService::updateStatus()`. The second argument is the status before the change, so a listener can tell an approval from an unapproval. Core listens here ([`CommentFollowupService`](../app/Services/CommentFollowupService.php)) to send thread-subscriber emails and in-app notifications the first time a comment becomes Approved. |
| `comment_deleted` | action | `int $id` | `CommentService::delete()`. Core listens here to delete the comment's reactions and reports. |
| `comment_is_spam` | filter | `bool $isSpam, string $guestName, ?string $guestEmail, ?string $guestUrl, string $content, ?string $ipAddress` | Applied identically in two places: `SiteController::submitComment()` and `::submitPageComment()` — the intended extension point for a spam-detection plugin. (Core's own Akismet integration is called inline at each of those same call sites, *not* through this filter.) The Lumora Shield plugin's Comment Analysis module is this filter's first real listener, pushing toward Spam based on content/behavioral heuristics (see `LumoraShieldService::commentIsSpam()`). Can only push a comment *toward* Spam — returning `true` sets Spam status; you cannot un-spam a comment another listener already flagged. |
| `comment_moderation_status` | filter | `CommentStatus $status, array $data` (`content` = the `Post`/`Page`, `user_id`, `parent_id`, `guest_name`, `guest_email`, `guest_url`, `text`, `ip_address`) | `SiteController::submitComment()`/`::submitPageComment()`, after the built-in moderation checks, Akismet, and `comment_is_spam` — the last word on a new comment's status, for custom moderation rules. Return `CommentStatus::Approved`, `::Pending`, or `::Spam`; any other value is ignored. Unlike `comment_is_spam`, this can also approve a comment the built-in rules would have held. |
| `comment_content_html` | filter | `string $html, Comment $comment` | `comment_list()` ([`include/comment-functions.php`](../include/comment-functions.php)), wrapping each comment's already-escaped, formatted text. Return trusted HTML — escape anything you add. |
| `comment_reaction_types` | filter | `array $types` (key ⇒ `['emoji' => string, 'label' => string]`) | [`CommentReactionService`](../app/Services/CommentReactionService.php)`::types()`, the set offered in emoji-reactions mode. Keys must be 1–20 lowercase letters, digits, or underscores; invalid entries are dropped. Like-only mode always uses the built-in `like`. |
| `contact_form_is_spam` | filter | `bool $isSpam, array<string, string> $data, string $ipAddress` | `ContactFormSubmissionHandler::handle()` (Contact Forms plugin, LPP-003) — applied after that plugin's own CSRF/honeypot/FormTiming/rate-limit/CAPTCHA/Akismet checks, right before persisting the submission. `$data` is every submitted field, keyed by field key (an arbitrary, per-form set — Name/Email/Subject/Message/etc.). Same can-only-push-toward-Spam contract as `comment_is_spam`. The Lumora Shield plugin's Contact Form Protection module is this filter's first listener, reusing `CommentAnalyzer::contentReasons()` against every field value joined together (see `LumoraShieldService::contactFormIsSpam()`). |

### Category lifecycle

| Name | Type | Args | Fires in |
|---|---|---|---|
| `category_saved` | action | `Category $category` | [`CategoryService`](../app/Services/CategoryService.php): `create()`, `update()`. |
| `category_trashed` | action | `int $id` | `trash()`. |
| `category_restored` | action | `int $id` | `restore()` — unlike posts/pages, categories *do* fire on restore. |
| `category_deleted` | action | `int $id` | `delete()` (permanent). |
| `category_merged` | action | `int $sourceId, int $targetId` | `merge()`, after the merge transaction completes. |

### Tag lifecycle

| Name | Type | Args | Fires in |
|---|---|---|---|
| `tag_saved` | action | `Tag $tag` | [`TagService`](../app/Services/TagService.php): `create()`, `update()`. |
| `tag_trashed` | action | `int $id` | `trash()`. |
| `tag_restored` | action | `int $id` | `restore()` — fires on restore, matching `category_restored`. |
| `tag_deleted` | action | `int $id` | `delete()` (permanent). |
| `tag_merged` | action | `int $sourceId, int $targetId` | `merge()`, after the merge transaction completes. |

### Media lifecycle

| Name | Type | Args | Fires in |
|---|---|---|---|
| `media_saved` | action | `array $media` (the reloaded row as an **array**, not an object — unlike every other `*_saved` hook above) | [`MediaService`](../app/Services/MediaService.php): `upload()`, `addLocalFile()` (for a file the application itself wrote, such as one unpacked from an archive; same size and type checks as an upload), `registerExistingFile()`, `replace()` only. **Not fired** by `updateMetadata()`, `move()`, `setVideoAssets()`, or either bulk-update method, even though those mutate the record — don't assume this is a general "media record changed" hook. |
| `media_deleted` | action | `int $id` | `MediaService::delete()`. |
| `download_deleted` | action | `int $id` (the deleted download's id) | `DownloadService::delete()` (Downloads plugin), after the row is removed and only when one was. The Downloads plugin's own GitHub import uses it to remove the download's source records; a plugin that keeps data keyed to a download can do the same. |
| `thumbnail_generated` | action | `int $mediaId, string $sizeName, string $path` | [`ThumbnailService`](../app/Services/ThumbnailService.php)`::generate()`, once per successfully generated size. |
| `thumbnail_generation_failed` | action | `int $mediaId, string $sizeName, string $errorMessage` | Same method's failure path. |
| `thumbnail_sizes` | filter | `array $sizes` (keyed by size name ⇒ `{width, height, mode, enabled}`) | `ThumbnailService::sizes()` — add or modify thumbnail size definitions. |
| `thumbnail_max_pixels` | filter | `int $configuredMaxPixels` | `ThumbnailService::generate()` — the decompression-bomb safeguard ceiling; raise or lower it. |
| `media_usage` | filter | `array $usages, int $mediaId` | [`MediaUsageChecker`](../app/Services/MediaUsageChecker.php) — add your own "in use by X" reasons (core already reports post/page featured-image, site logo, favicon, default OG image usage) so the Media Library's delete-confirmation dialog also warns about your plugin's own usage of an image. |

### User lifecycle

| Name | Type | Args | Fires in |
|---|---|---|---|
| `user_saved` | action | `?User $user` (reloaded) | [`UserService`](../app/Services/UserService.php): `update()`, `updateAvatar()`, and `restore()`. Not fired for password changes or last-active updates. Core uses it to purge the page cache, since a display name or avatar appears in bylines. |
| `user_deleted` | action | `int $id` | `UserService::delete()` and `trash()`, only when a row was affected. |

### Registration

| Name | Type | Args | Fires in |
|---|---|---|---|
| `user_registered` | action | `User $user` | [`RegistrationService`](../app/Services/RegistrationService.php), right after a public sign-up becomes an account, whether by confirming the email or by an administrator's approval. Not fired for accounts an administrator adds or an import creates. |
| `registration_spam_reasons` | filter | `array $reasons`, `array $context` (`username`, `email`, `display_name`, `ip_address`) | `RegistrationService::register()`, after the visitor's own mistakes are ruled out. Return the reasons array with any strings added to drop the sign-up silently: the visitor is told "Check your email" either way and the reasons are written to the security log, so a bot can't tune against them. Return `$reasons` unchanged to allow it. Lumora Shield listens here to drop sign-ups whose username or display name contains a spam word. Names that must be refused with a visible message (reserved names such as "support") are handled in core's validation instead, since this hook is silent. |

### Rendering / output

| Name | Type | Args | Fires in |
|---|---|---|---|
| `head_assets` | action | none | Theme convention, not core — `content/themes/lumora-classic/header.php` calls `do_action('head_assets')` right before `</head>`; every theme is expected to do the same (mirrors WordPress's `wp_head`). The Font Awesome plugin listens here to print its `<link>` tag. |
| `footer_assets` | action | none | Same theme convention, fired right before `</body>`. **Core itself listens here** ([`FooterAssets`](../app/Core/Theme/FooterAssets.php), registered in `include/bootstrap.php`) to emit lightbox/player/embed script tags, and [`SearchAssets`](../app/Core/Theme/SearchAssets.php) for search box suggestions — a theme that skips this hook silently breaks `the_post_thumbnail_lightbox()`, `[lumora_audio]`/`[lumora_video]`, auto-embeds, and search suggestions. [`ScriptQueue`](../app/Core/Theme/ScriptQueue.php) also listens here (and on `head_assets`) to print scripts queued with `enqueue_script()`, so a plugin that needs a script on the public site calls `enqueue_script('my-plugin', $url)` instead of echoing a `<script>` tag itself. The scripts core prints on this hook add `defer` when Settings › Performance has deferring on. |
| `font_stylesheet_urls` | filter | `array $urls` (empty) | [`font_stylesheet_urls()`](../include/theme.php), called by `the_font_stylesheets()` when a theme passes no addresses and by Settings › Performance when it offers fonts for local hosting. A theme's `functions.php` (or a plugin) appends `https://fonts.googleapis.com/css2?...` addresses; anything else is ignored when the tags are printed. |
| `get_header` / `get_footer` / `get_sidebar` | action | none | Fired at the top of the corresponding [`get_header()`/`get_footer()`/`get_sidebar()`](../include/theme.php) template-tag function, before the partial is rendered. |
| `comments_template_html` | filter | `?string $html` (null), `array $vars` | `comments_template()`, before anything renders. Return a string to replace the whole built-in comment section (a third-party commenting system); the `comments_template` action and the theme's `comments.php` are then skipped. |
| `comments_template` | action | `array $vars` (the same view data `comments.php` receives: `post` or `page`, `current_user`, …) | Fired inside `comments_template()`, before `comments.php` renders. Core listens here to render the comment-subscription panel (`comment_subscription_panel()`). |
| `comment_form_fields_after` | filter | `string $html, Post\|Page $content, ?User $currentUser, ?int $parentId, string $formId` | [`comment_form()`](../include/comment-functions.php), just before the submit button of every comment and reply form — return extra fields (trusted HTML, not escaped). Core adds the "Notify me of new comments" checkbox here when comment subscriptions are on. |
| `content_html` | filter | `string $html, string $rawContent, ContentFormat $format` | [`ContentRenderer`](../app/Services/ContentRenderer.php)`::render()` — the *final* HTML filter, after format-specific rendering, sanitization, and lightbox-attribute injection. Font Awesome's `[icon]`-shortcode handling uses this at priority 20 specifically to run after other subscribers. Core's own `[lumora_folder_gallery]` shortcode ([`FolderGalleryShortcode`](../app/Services/FolderGalleryShortcode.php)) and `[lumora_audio]`/`[lumora_video]` ([`MediaPlayerShortcode`](../app/Services/MediaPlayerShortcode.php)) are also registered here, at the default priority — see Shortcodes below. Every callback runs in one single pass, in priority order, each one seeing the *previous* callback's output text — not a separate re-scan per callback. The WordPress Importer plugin's `NextGenGalleryShortcode` relies on this: it rewrites NextGEN Gallery shortcode text into `[lumora_folder_gallery ...]` syntax at priority **5**, specifically so `FolderGalleryShortcode`'s own priority-10 callback still sees and renders that rewritten text within the same pass — a plugin that rewrites one shortcode into another must always register at a lower priority than the shortcode it's rewriting into. |
| `markdown_html` | filter | `string $html, string $rawContent` | Same method, Markdown-only, applied to the parser's raw HTML output *before* sanitization. |
| `wysiwyg_html` | filter | `string $html` | Same method, HTML-format-only, before sanitization. |
| `markdown_editor_hidden_buttons` | filter | `string[] $names` | Post/Page/Downloads Markdown editor ([`lp_markdown_editor_config()`](../include/helpers.php)). Built-in toolbar button names to remove, e.g. `align-justify`, `font-color`, `more-tag`, `media-library`, `table`, `fullscreen`, `guide`. |
| `markdown_editor_buttons` | filter | `array $buttons` (`{name, title, icon, before, after}[]`) | Same method. Adds toolbar buttons that wrap the selection in `before`/`after` text. `name` is lowercase letters/digits/hyphens, `icon` a Font Awesome 4 class such as `fa-star`; invalid entries are dropped (see [`MarkdownEditorConfig`](../app/Core/Content/MarkdownEditorConfig.php)). No custom JavaScript, since the admin CSP forbids it. |
| `markdown_editor_autosave_seconds` | filter | `int $seconds` (default 15) | Same method. Draft autosave interval, clamped to 5–300. |
| `wysiwyg_editor_hidden_buttons` | filter | `string[] $names` | Post/Page/Downloads visual (TinyMCE) editor ([`lp_wysiwyg_editor_config()`](../include/helpers.php)). Built-in toolbar button names to remove, e.g. `lumoraFontColor`, `lumoraMoreTag`, `superscript`, `subscript`, `lumoraInlineCode`, `pastetext`, `blockquote`, `table`. |
| `wysiwyg_editor_buttons` | filter | `array $buttons` (`{name, title, text, before, after}[]`) | Same method. Adds toolbar buttons that wrap the selection in `before`/`after` HTML. `name` is lowercase letters/digits/hyphens, `text` an optional label of up to 12 characters (defaults to `title`); invalid entries are dropped (see [`WysiwygEditorConfig`](../app/Core/Content/WysiwygEditorConfig.php)). The inserted HTML still passes through the sanitizer on save. No custom JavaScript, since the admin CSP forbids it. |
| `wysiwyg_editor_autosave_seconds` | filter | `int $seconds` (default 15) | Same method. Draft autosave interval, clamped to 5–300. |
| `embed_providers` | filter | `array $providers` (`{key, label, match, allow, allowfullscreen, aspect, type?}[]`) | [`EmbedService`](../app/Services/EmbedService.php)`::providers()` — register an auto-embed provider beyond the built-in ones. |
| `embed_html` | filter | `string $html, string $providerKey, string $src` | `EmbedService`, the final embed markup for one matched URL (two call sites: the default iframe path, and a `'blockquote'`-wrapped non-iframe path — see `embed_providers` above). |
| `security_headers` | filter | `array $headers` (header name => value) | Applied in [`include/bootstrap.php`](../include/bootstrap.php) right before the headers are sent, next to `csp_directives`: `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`, `Permissions-Policy`, and `Strict-Transport-Security` (only over HTTPS, and only when the site owner switched HSTS on). Change a value to relax it, for example to allow geolocation for a map plugin, or unset a key to drop that header. |
| `csp_directives` | filter | `array $directives` | Applied last in [`include/bootstrap.php`](../include/bootstrap.php), after plugins and the theme's `functions.php` have loaded, right before the CSP header is sent. If your plugin/theme loads anything from an external origin, whitelist it here (see Font Awesome's `filterCsp()` for a real example). |
| `feed_channel` | filter | `array{title, description} $channel` | [`FeedService`](../app/Services/FeedService.php)`::channel()` — the site-wide RSS/Atom feed. |
| `feed_category_channel` | filter | `array{title, description} $channel, Category $category` | `FeedService::categoryChannel()` — per-category feed variant. |
| `feed_tag_channel` | filter | `array{title, description} $channel, Tag $tag` | `FeedService::tagChannel()` — per-tag feed variant. |
| `feed_author_channel` | filter | `array{title, description} $channel, User $author` | `FeedService::authorChannel()` — per-author feed variant. |
| `feed_pages_channel` | filter | `array{title, description} $channel` | `FeedService::pagesChannel()` — the site-wide Pages feed (`/pages/feed`). |
| `feed_comments_channel` | filter | `array{title, description} $channel` | `FeedService::commentsChannel()` — the site-wide comments feed (`/comments/feed`). |
| `feed_post_comments_channel` | filter | `array{title, description} $channel, Post $post` | `FeedService::postCommentsChannel()` — a single post's comment-thread feed. |
| `feed_item` | filter | `array{post, authorName, description, content, thumbnailUrl, thumbnailType, thumbnailLength, categoryNames, tagNames} $item, Post $post` | `FeedService::buildItem()` — applied to every feed `<item>`, across the site-wide, per-category, per-tag, and per-author feeds. `categoryNames`/`tagNames` are plain `string[]` — the post's assigned category/tag names, rendered as RSS2 `<category>`/Atom `<category term>`/JSON Feed `tags`. |
| `feed_page_item` | filter | `array{page, authorName, description, content, thumbnailUrl, thumbnailType, thumbnailLength} $item, Page $page` | `FeedService::buildPageItem()` — the Pages feed's counterpart of `feed_item`, applied to every `<item>` in `/pages/feed`. |
| `feed_comment_item` | filter | `array{comment, description, content} $item, Comment $comment` | `FeedService::buildCommentItem()` — applied to every comment feed's `<item>`, across the site-wide comments feed and every post's own comment-thread feed. `SiteController` adds `link`/`title` after this filter runs, so a listener only ever sees `description`/`content`. |
| `feed_formats` | filter | `array<string, callable> $formats` | `SiteController::resolveFeedFormat()`/`renderCustomFormat()` — registers a custom feed format beyond the built-in `rss`/`atom`/`json`. Add `$formats['podcast'] = $renderer` where `$renderer` is `callable(string $format, array $channel, array $items, string $channelLink, string $selfLink, string $family): string`, `$family` being `'posts'`/`'pages'`/`'comments'` (which item shape `$items` carries — see `FeedService`'s own item-shape docblocks per family). Once registered, `{feed-url}/podcast` renders it on every feed family (site-wide/category/tag/author/Pages/comments/a plugin's own registered type). |
| `feed_content_type` | filter | `string $contentType, string $format` | `SiteController::feedContentType()` — supplies the `Content-Type` header for a custom format registered via `feed_formats`; called only when `$format` isn't `rss`/`atom`/`json`. |
| `feed_types` | filter | `array<string, array{channel: callable, items: callable, shape?: string, link?: string}> $types` | `SiteController::customTypeFeed()`/`registeredFeedTypes()` — registers an entirely new feed reachable at `/feed/x/{type}` (and `/feed/x/{type}/{format}`), not scoped to any existing category/tag/author/post. `channel`/`items` are zero-argument callables returning the same shapes `FeedService::channel()`/`items()` (or the `pages`/`comments` equivalents) return; `shape` picks which `emit*Feed()` family renders them (default `'posts'`); `link` overrides the channel's home-page link (defaults to `home_url()`). |
| `feed_generated` | action | `string $format` (`'rss'`/`'atom'`/`'json'`, or a `feed_formats`-registered custom format) | `SiteController::feed()`/every other feed handler, fired **after** the feed body has already been echoed — output/headers are already sent, so a listener can observe/log but not modify the response. |
| `lumora_shield_author_archive_visible` | filter | `bool $visible, User $author, int $publishedPostCount` | `SiteController::author()` — decides whether a resolved `/author/{slug}` request actually renders, called *after* core has already 404'd a zero-published-post author unconditionally (no downside to that half — see the method's own docblock), so `$visible` always arrives `true` here. `SiteController::authorFeed()` fires the same filter for `/author/{slug}/feed`, so a plugin only has to handle this filter once to cover both. The Lumora Shield plugin's Stop User Enumeration module uses this filter for its one remaining optional tradeoff: hiding every author archive outright, including real ones with published posts. |
| `lumora_shield_bypass_analysis` | filter | `bool $bypass, string $source, string $ipAddress, string $email` | `LumoraShieldService::commentIsSpam()`/`contactFormIsSpam()` (Lumora Shield plugin), applied before any of its checks run. Return exactly `true` to exempt that submission from Shield's content and behavior checks, for example for a verified customer or a partner's IP address; any other return value, including a truthy one, is ignored. `$source` is `'comment'` or `'contact_form'`, and `$email` is empty when the submission has none (for a contact form it is the first field that looks like an email address). It affects only this plugin: core's own checks and Akismet still run. |
| `lumora_shield_enumeration_blocked` | action | `string $slug, string $reason, string $ipAddress` | `SiteController::author()`/`authorFeed()` — fired on every blocked `/author/{slug}` or `/author/{slug}/feed` request (`$reason` is one of `'unknown_user'`/`'zero_posts'`/`'hidden_by_setting'`), a no-op unless something listens. The Lumora Shield plugin's Monitoring sub-module listens here to log the attempt. |
| `gettext` | filter | `string $text, string $domain` | Inside `__()` ([`include/helpers.php`](../include/helpers.php)) — there's no built-in translation loader, this filter is the extension point for one. `_e()` calls `__()` internally, so it's covered too. |

### Shortcodes

See [`SHORTCODES.md`](SHORTCODES.md) for the user-facing reference (every currently-registered shortcode's attributes and copy-paste examples). This section covers building your own.

A shortcode's actual *rendering* is still just a plugin or core class that hooks the `content_html` filter above and does its own `preg_replace_callback()` over a fixed pattern — see `content/plugins/downloads/src/DownloadsShortcode.php` for the reference plugin implementation, or `FolderGalleryShortcode` below for the core equivalent. Registering a shortcode with `register_shortcode()` (LP-110) is a separate, optional step on top of that: it adds the shortcode to the editor toolbar's "Insert Shortcode" picker (`admin/assets/js/content-editor.js`'s `openShortcodePicker()`), a real form built from the attribute fields you describe, instead of the admin typing `[shortcode attr="value"]` by hand. It changes nothing about how the shortcode itself renders.

```php
use LumoraPress\Core\Shortcodes\ShortcodeField;
use LumoraPress\Core\Shortcodes\ShortcodeFieldType;

register_shortcode('my_shortcode', 'My Shortcode', [
    new ShortcodeField('category_id', 'Category', ShortcodeFieldType::Select, required: true, choices: ['1' => 'Screenshots']),
    new ShortcodeField('show_size', 'Show file size', ShortcodeFieldType::Checkbox, default: '0'),
]);
```

`ShortcodeField`'s `$type` is one of `Text`, `Number`, `Checkbox`, `Select` (needs `$choices`, value => label), or `Icon` (opens Font Awesome's own icon-browser dialog instead of a plain control — see `font-awesome.php`'s own registration for the pattern, including how an Icon field auto-fills a sibling field literally named `style`). A field left at its `$default` value is omitted from the inserted shortcode entirely, the same minimal text typing it by hand would produce.

`register_shortcode()` takes an optional fourth argument, `$tag`: the shortcode the picker actually inserts, when that isn't `$name`. `$name` only identifies the picker entry, so registering the same name twice replaces the first. Give an entry its own `$name` and the shared `$tag` to offer one shortcode in the picker more than once with different fields, as the Downloads plugin does for `lumora_downloads` (a category entry, plus a "Single Download" entry that inserts `[lumora_downloads download_id="…"]`):

```php
register_shortcode('lumora_downloads_single', 'Single Download', [
    new ShortcodeField('download_id', 'Download ID', ShortcodeFieldType::Number, required: true),
], 'lumora_downloads');
```

`ShortcodeField` also takes `alwaysInclude: true`, which keeps the attribute in the inserted text even when it's empty or equal to its default. The picker normally omits those, so use it for a blank slot the author fills in afterwards, as the Lumora Gallery Shortcodes plugin's "Images by ID" entry does to insert `[lumora_gallery_album image_id=""]`.

A plugin whose fields need database-backed choices (a live list of Folders or Download categories, say) can't call `register_shortcode()` directly from its own top-level file — plugin main files load before Kernel exists (see "Discovery & loading" below). Hook the `register_shortcodes` action instead:

| Name | Type | Args | Fires in |
|---|---|---|---|
| `register_shortcodes` | action | `ShortcodeManager $registry, Kernel $kernel` | The end of `include/bootstrap.php`, right after `$kernel` is built. `wordpress-importer.php`, `downloads.php`, `contact-forms.php`, and `link-directory.php` all use this to build their own choices from `$kernel`'s services; `font-awesome.php` uses it too, for consistency, even though its fields need no database access. `lumora-gallery-shortcodes.php` also hooks it, but queries its own separately-configured Gallery connection directly rather than through `$kernel` — its data has nothing to do with this site's own database. |

| Shortcode | Registered by | Syntax |
|---|---|---|
| `[icon]` | Font Awesome plugin (LPP-002) — `FontAwesomeService`, wired in `font-awesome.php` | `[icon name="star" style="solid"]` — see `FontAwesomeService::icon()`'s own docblock for the full attribute list (`color`, `class`, `label`, `animation` too — only `name`/`style`/`label` are registered for the picker). |
| `[lumora_folder_gallery]` | Core — [`FolderGalleryShortcode`](../app/Services/FolderGalleryShortcode.php), wired in `include/bootstrap.php` | `[lumora_folder_gallery folder_id="12" size="medium" link="full"]` — renders every image in Media folder `folder_id` as a row of thumbnails. `ids="12,15,20"` instead lists Media image IDs, shown in the order written (a deleted or non-image ID is skipped, at most 200 are used) and taking precedence over `folder_id`; the editor's "Insert As: One gallery" option on a multi-selection builds this form. `size` is `small` (default, ThumbnailService's cropped square "Thumbnail"), `medium`, `large`, or `full` — same size names the single Insert Image picker uses; a size larger than an image's own real dimensions never upscales it (ThumbnailService never generates a thumbnail bigger than its source), so that image renders at its own true, smaller size instead — `resolveImage()`'s `isCropped` flag (true only for a real generated crop, driving the `is-cropped` CSS modifier class) is what tells the theme's CSS when it's actually safe to force the fixed square box. `link` is `none` (default) or `full` (wraps each thumbnail in a link to the full-size image, joining the post's PhotoSwipe lightbox gallery the same way an Insert Image "Link To: Media File" image does). A missing/deleted folder, or a folder with no images, renders nothing. Inserted via the content editor's own dedicated "Insert Folder" toolbar button, not the generic shortcode picker — not registered with `register_shortcode()`. |
| `[lumora_audio]`/`[lumora_video]` | Core — [`MediaPlayerShortcode`](../app/Services/MediaPlayerShortcode.php), wired in `include/bootstrap.php` | `[lumora_audio id="12"]`/`[lumora_video id="12"]` — renders the given Media item as a native `<audio>`/`<video>` player, Plyr-enhanced client-side (see "Also see" below). `id` must resolve to a Media item whose mime type actually matches (`audio/*`/`video/*`); a missing `id`, unresolvable id, or mime-type mismatch (e.g. `[lumora_video]` pointed at an MP3) renders nothing. A video's optional poster image/WebVTT caption track (set on the Media item's own edit screen) render as the `poster` attribute/a `<track>` child automatically. Both are inserted via the content editor's dedicated "Insert Audio"/"Insert Video" toolbar buttons, not the generic shortcode picker — not registered with `register_shortcode()`. |
| `[sdm_show_dl_from_category]` | WordPress Importer plugin (LPP-004/LPP-007) — `DownloadsShortcode`, wired in `wordpress-importer.php` | `[sdm_show_dl_from_category category_slug="game-of-thrones" show_size="1"]` — every download filed under the Media folder whose slugified name matches `category_slug`. That file's own `[sdm_download]`/`[sdm_latest_downloads]` shortcodes are unregistered — still typeable by hand. |
| `[lumora_downloads]` | Downloads plugin (LPP-008) — `DownloadsShortcode`, wired in `downloads.php` | `[lumora_downloads category_id="3" show_size="1"]` — every download in the given Download category (a wholly separate table/concept from Media Folders — see `DownloadCategory`'s own docblock). `download_id`/`count`, the single-download and "newest N" variants, are unregistered — still typeable by hand. |
| `[lumora_recent_downloads]` | Downloads plugin (LPP-029) — `DownloadsShortcode`, wired in `downloads.php` | `[lumora_recent_downloads per_page="10" category_id="3" show_size="1"]` — live downloads newest first, a page at a time (`downloads_page` query parameter; `per_page` 1–100, default 10; `category`/`category_id` optional). Page links come from `render_pagination()`. |
| `[contact_form]` | Contact Forms plugin (LPP-003) — `ContactFormShortcode` (`content/plugins/contact-forms/src/`) | `[contact_form id="1"]` — renders the given form (see Contact Forms &rsaquo; All Forms for each form's id/shortcode). GET-time rendering only; the actual submission POSTs to a dedicated route (see "no hook to register a public route," above), not this shortcode. Registered (LPP-017) — picker's `id` field lists every form by title, via `ContactFormService::listAll()`. |
| `[lumora_link_directory]` | Link Directory plugin (LPP-026) — `LinkDirectoryShortcode`, wired in `link-directory.php` | `[lumora_link_directory]` with no attributes lists every category (and sub-category) with its own link count. `[lumora_link_directory category_id="3"]` (or `category="Fansites"`) shows that category's own links — title, thumbnail, description, and URL for each, from the plugin's own `link_directory_links`/`link_directory_categories` tables (unrelated to Media Folders or Downloads' own category taxonomy). `link_id`, the single-link variant, is unregistered — still typeable by hand. |
| `[nggallery]`/`[album]`/`[ngg_images]`/`[ngg]` | WordPress Importer plugin (LPP-016) — `NextGenGalleryShortcode` (`content/plugins/wordpress-importer/src/`), wired in `wordpress-importer.php` at priority 5 | Not rendered directly — recognizes migrated NextGEN Gallery shortcode text (`[nggallery id="X"]`/`ids="1,2"`, `[album id="X"]`, `[ngg_images source="galleries"/"albums" container_ids="X"]`, `[ngg src="galleries"/"albums" ids="X" ...]`) and rewrites it into `[lumora_folder_gallery folder_id="Y" link="full"]`, resolving each NextGEN gallery/album id to its imported Folder via `ContentImportRegistry::existingLocalId('wordpress_import', 'folder', $externalId)` — the same `'folder'` provenance `WordPressImportService::createOrUpdateFolder()` already records. `[nggtags]`/`[ngg_slideshow]` are left unrewritten (no static-grid equivalent). Unregistered — no shortcode picker entry, since it's a rewrite of existing migrated content, not something an author types by hand. |
| `[lumora_gallery_album]`/`[lumora_gallery_newest]` | Lumora Gallery Shortcodes plugin (LPP-015) — `GalleryShortcode` (`content/plugins/lumora-gallery-shortcodes/src/`), wired in `lumora-gallery-shortcodes.php` | `[lumora_gallery_album album_id="12"]` (or `folder="..."`, or `count="N"` for the newest N, or `image_id="4,9,12"` for specific images — `album_id`/`folder` is optional with `image_id`, since an image id is already globally unique) and `[lumora_gallery_newest count="10"]` (newest N across every public album). Reads a *separately-configured Lumora Gallery site's own database* directly (`GallerySettingsService`, Settings screen credentials) — a different application's data, not anything in this site's own database. Since LPP-021, `GallerySettingsService` holds any number of named connections (keyed by slug) rather than one; both shortcodes accept a `gallery="{slug}"` attribute picking which connection to read from, defaulting to whichever connection `GallerySettingsService::defaultConnection()` names when omitted — every `album_id`/`image_id` in one shortcode instance resolves against that single connection. Partially registered (LPP-017): `[lumora_gallery_album]`'s picker form covers only the "whole album" variant (`album_id`, listed via `GalleryQueryService::listAlbums()` against the *default* connection only) plus the new `gallery` Select (choices = every configured connection) — `count`/`image_id`, and `album_id` from a non-default connection, stay typeable by hand. `[lumora_gallery_newest]`'s `count`/`gallery` are registered in full. An unconfigured or unreachable Gallery connection, or an unknown `gallery` slug, yields an empty `album_id` choice list / empty render rather than an error. |

### Theme Options & settings

| Name | Type | Args | Fires in |
|---|---|---|---|
| `register_theme_options` | action | `ThemeOptions $themeOptions` | Fired once at bootstrap, after the active theme's `functions.php` has loaded and after core's own sixteen built-in fields are registered. Values are scoped per active theme (LP-123) — see [`THEME-DEVELOPMENT.md`](THEME-DEVELOPMENT.md)'s Theme Options section for the registration pattern and the Appearance &rsaquo; Customize screen's template tags. |
| `option_changed` | action | `string $key, string\|null $serialized` | [`PressConfig`](../app/Core/PressConfig.php)`::setOption()` — fires on **every** option write anywhere in the app, including in-memory-only config with no database bound. The single most universal "something in settings changed" hook. |
| `general_settings_saved` | action | `string $section` (`'site_settings'` \| `'date_time_settings'` \| `'footer_settings'` \| `'seo_settings'`) | `admin/views/settings/general.php`, once per successfully-saved sub-form. **Not fired** by that same screen's Feed, Revision, or Editor sub-forms — those save silently. Don't treat this as a complete "any setting changed" event; use `option_changed` for that instead. |
| `maintenance_mode_toggled` | action | `bool $enabled` | `admin/views/maintenance/maintenance-mode.php` — both the full settings form and the quick Dashboard toggle fire this. |
| `maintenance_mode_bypass` | filter | `bool $bypasses, ?User $user` | [`MaintenanceGate`](../app/Core/Http/MaintenanceGate.php)`::bypassesFor()` — add bypass rules beyond the built-in capability check and the administrator's IP whitelist. `$bypasses` already reflects both. Guests (`$user === null`) pass through with `$bypasses = true` only when their IP address is whitelisted. |
| `maintenance_page_data` | filter | `array<string, mixed> $data` | `MaintenanceGate::respond()` — the variables handed to the theme's `maintenance.php` (`page_title`, `message`, `return_at`, `countdown_to`). `message` is rendered, sanitized HTML (the stored `maintenance_message` run through `ContentRenderer` in its `maintenance_message_format`), not plain text, so escape nothing you add to it that is already HTML, and escape anything that isn't. Return the array with changed values or extra keys; the original keys are kept if you leave them out. |
| `maintenance_page_content` | action | — | The theme's `maintenance.php`, inside the page container — print extra status information or widgets for visitors. |

### Admin UI extension points

| Name | Type | Args | Fires in |
|---|---|---|---|
| `plugin_action_links_{$slug}` | filter | `array<int, array{label: string, url: string}> $links` | `admin/views/plugins.php`, once per plugin (`$slug` is that plugin's own directory slug, e.g. `plugin_action_links_lumora-shield`) — return `[...$links, ['label' => 'Settings', 'url' => admin_url('...')]]` to add one-click links into the list-table row, grid card, and Details panel action areas, positioned before the built-in Details/Activate/Deactivate/Delete links. Register it from your plugin's own bootstrap file, not conditionally elsewhere — an inactive plugin's bootstrap never runs, so the filter simply never fires and nothing renders. See `content/plugins/lumora-gallery-shortcodes/lumora-gallery-shortcodes.php` for a plugin registering two links, or `content/plugins/lumora-shield/lumora-shield.php` for a plugin with no top-level menu of its own pointing at two different existing screens. |
| `lp_plugin_details_panel` | action | `PluginInfo $info` | `admin/views/plugins.php`, inside a plugin's expanded details panel — render extra UI about a plugin here. |
| `lp_theme_details_panel` | action | `ThemeInfo $info` | `admin/views/appearance/themes.php`, same pattern on the Themes screen. |
| `dashboard_widgets` | action | `User $currentUser` | `admin/views/dashboard.php` — a listener `echo`s one complete `<section class="lp-admin__widget">...</section>` block, matching every built-in panel's shape. Added for the Visitor & Post View Statistics plugin (LPP-014), but generic — a no-op unless something listens, and any plugin can use it to add a Dashboard panel without a core code change. Unlike `lp_plugin_details_panel`/`lp_theme_details_panel` above, this is the *only* Dashboard extension point — there is no equivalent hook for any other admin screen (see the menu/page note below). |
| `post_editor_panels` | action | `Post $post, User $currentUser, Kernel $kernel` | `admin/views/posts/new.php`, below the Excerpt field when editing an existing post. Echo a complete `<section class="lp-admin__panel">` with an `<h2>`. It sits inside the editor's own form, so don't echo a `<form>` here: give your controls a `form="…"` attribute naming a form you print on `post_editor_forms`, and prefix their names so they can't be mistaken for the editor's fields. |
| `post_editor_forms` | action | `Post $post, User $currentUser, Kernel $kernel` | The same file, after the editor's form. Print the forms your panel's controls belong to. |
| `post_editor_action` | filter | `?string $redirect, string $form, array $input, User $currentUser, Kernel $kernel` | `admin/views/posts/new.php`, on every POST that carries a `form` field. For your own `form` value, do the work and return the address to redirect to; otherwise return `$redirect` unchanged. Core checks neither permissions nor CSRF for you here. |
| `crossposter_providers` | filter | `array<string, CrosspostProvider> $providers, Kernel $kernel` | The Crossposter plugin. Add a service, keyed by its `id()`, to have it appear on Settings &rsaquo; Crossposter and in the post editor. Implement `LumoraPress\Plugins\Crossposter\CrosspostProvider`: it only talks to the service's API (connect, send, update, and `features()` for send modes, full-content and editing support, per-send tags and any character limit, with `CrosspostContent::shortText()` for short services). Permissions, CSRF, the sent record, duplicate warnings and logging are handled for you, and `CredentialStore` keeps keys encrypted. A plugin that uses this should name `crosspost` in `Requires Plugins:`. |
| `posts_list_columns` | filter | `array<string, string> $columns, array<int, Post> $posts, User $currentUser` | `admin/views/posts/all-posts.php`, once per page render and not in the Trash view. Add `column_id => 'Heading'` entries to put an extra column between Date and the row actions. `$posts` is the current page's posts, so a plugin can load its column's data for all rows in one query instead of one per row. Used by Visitor Stats for its Views column. |
| `posts_list_column` | action | `string $column, Post $post` | `admin/views/posts/all-posts.php`, once per row for each column a `posts_list_columns` listener added. Echo the cell's contents (escaped); the `<td>` itself, with a `lp-table__{column}` class, is rendered by core. Ignore any `$column` that isn't yours. |
| `statistics_widget_items` | filter | `array<string, int> $stats, array $settings` | The Statistics widget (`CoreWidgets`), before it renders. `$stats` maps a label to a count (Posts, Pages, Comments, Users); add or remove entries. The widget shows on public pages that may be served from the page cache, so a figure that changes between content edits can lag. Used by Visitor Stats for its optional Views line. |
| `dashboard_widget_ids` | filter | `array<int, string> $ids, User $currentUser` | `admin/views/dashboard.php`, evaluated before `dashboard_widgets` fires. Since LP-134 (reorderable Dashboard widgets), a plugin that wants its `dashboard_widgets` panel to be individually drag-repositionable among the built-in widgets — not permanently pinned last — must **both** register its widget's stable id here (append it to `$ids` and return it, gated by the exact same condition the `dashboard_widgets` listener itself uses, so a widget that won't render this request doesn't reserve a slot in the saved order either) **and** give its own `<section class="lp-admin__widget">` in the `dashboard_widgets` listener the matching `data-lp-sortable-item data-lp-sortable-id="your_id"` attribute plus a `data-lp-drag-handle` element inside its `<h2>` — see `content/plugins/visitor-stats/views/dashboard-widget.php` for the exact markup shape to copy. A plugin that skips this still works exactly as before (its panel just always renders last, un-draggable). If more than one plugin registers an id here at the same time, their `dashboard_widgets` output still all arrives in one combined block (there's no way to fire the action for a single registered id in isolation), so it renders as one contiguous group positioned at whichever of those plugins' ids sorts earliest in the saved order — true independent reordering between two different plugins' widgets isn't supported yet. |
| `admin_search_entries` | filter | `array<int, array{label: string, route: string, capability?: string\|null, parent?: string, keywords?: string}> $entries, User $currentUser` | `admin/index.php`, once per admin request, right after the menu array is built. Adds screens to the admin search box (header suggestions and the results page). The admin menu itself is indexed automatically, so this is only for a screen the menu doesn't list, such as a tab inside one of your plugin's pages. `route` is the path after `/admin/` (for example `plugins/my-plugin`), `capability` is checked per user so nobody is offered a screen that would answer 403 (omit it for a screen every signed-in user may open), `parent` is the section name shown beside the result, and `keywords` is a space-separated list of extra words that should find it. An entry missing `label` or `route`, or whose route is already in the index, is ignored. |
| `admin_sidebar_alerts` | filter | `array<int, array{variant: string, url: string, title: string, label: string}> $alerts, User $currentUser` | `admin/views/layout-header.php`, on every admin screen (this file is the shared page chrome). Added for Visitor Stats' stale-GeoIP-data notice (LPP-025), generalizing the two condensed sidebar alerts core already showed for the `install/` directory and maintenance mode (LP-177) into a filter any plugin can add a third (or more) entry to, instead of those two staying a hardcoded special case. Each entry renders as `<a class="lp-alert lp-alert--{variant} lp-admin__sidebar-alert" href="{url}" title="{title}">{label}</a>` — `variant` is normally `'error'` or `'warning'` (any `.lp-alert--*` modifier works), `title` is the full explanation (the row itself truncates to one line), and `label` is trusted HTML, not escaped, same convention as `dashboard_widgets`' own output — inline tags like `<strong>`/`<code>` are fine, arbitrary markup from an untrusted source is not. See `content/plugins/visitor-stats/visitor-stats.php` for a real registration. |

**There is no hook or API for a plugin to add its own admin menu item or page** (the `dashboard_widgets` hook above only lets a plugin add content *inside* the existing Dashboard screen, not register a new one). The shipped plugins work around this three different ways, all variations on the same `{slug}Active` boolean computed once in `admin/index.php` from the active-plugins option and shared into the target view via normal PHP `require`-scope: Dummy Content's admin section is wired directly into an existing core view (Maintenance › Tools), not registered dynamically — Lumora Sweep (LPP-022) does the same into that identical screen, as a second `$tabs`/`?tab=` tab alongside Dummy Content's own section rather than a separate gated block, following `admin/views/settings/security.php`'s existing `$tabs`/`?tab=` convention for a plugin adding a tab to an existing screen. WordPress Importer (LPP-004) does the same into a different existing, always-present menu slot (Maintenance › Import — `admin/views/maintenance/import.php`). Font Awesome (LPP-002) instead gets a real settings screen of its own by hand-adding one nested child under an *existing* parent that already supports children (`Appearance`) — a plain `...($xActive ? ['slug' => ['label' => ..., 'icon' => ..., 'capability' => ...]] : [])` spread into that parent's `children` array in `admin/index.php`'s `$menu`, resolved to `admin/views/{parent}/{slug}.php` by the normal `views/{page}/{subpage}.php` routing (a single flat child is fine; only add nested grandchildren of your own once a second sibling actually needs one). Emoji Picker (LPP-006) used the same shape until `Settings › Writing` became a core screen (it holds the default-editor settings); the plugin's panel now appears on that screen, gated on the `$emojiPickerActive` flag, so a plugin can also add a panel to a screen core already owns. Downloads (LPP-008), Contact Forms (LPP-003), and Link Directory (LPP-026) instead each get a real *top-level* menu entry of their own, since their admin screens are their entire reason to exist — the same `{slug}Active` gate, just wrapping a whole new top-level `$menu` array entry instead of a nested child. A child entry may also carry an optional `'group' => 'Heading'` key; the sidebar prints a non-clickable heading whenever the group changes between consecutive children (Settings uses this), so a child you add to a grouped parent should name an existing group or sit next to the group it belongs with. Lumora Gallery Shortcodes sits under the `Plugins` parent as one child. Menu entries understand a few more optional keys: `'index_child'` on a parent serves that child at the parent's own address; `'view'` on a child names its view file instead of the default `views/{parent}/{child}.php`; `'hidden' => true` keeps a routable entry out of the sidebar; `'tabs' => [slug => label]` on a child draws a strip of links to sibling pages above the page title, and each sibling is a hidden child with `'tab_parent'` naming the owner so the sidebar still highlights it; and `'sidebar_only' => true` on a parent makes a section with no screen of its own whose children each carry a `'route'` to an existing screen (Content Tools works this way). Downloads, Link Directory, and Contact Forms still route at their own top-level addresses, hidden from the sidebar, so their URLs never moved. If your plugin needs admin UI and no existing menu slot fits, pick whichever of these three shapes matches how central the admin UI is to the plugin's purpose, rather than assuming a registration hook exists.

**There is likewise no hook or API for a plugin to register its own public-facing route.** Every route is hardcoded in `include/bootstrap.php` and dispatched before any plugin's own request-time code runs again. This matters specifically for a plugin whose shortcode needs to *process* a form submission (not just render one): a `content_html`-filter callback runs too late in the response to safely `header()` redirect from inside it — classic PHP theme templates in this codebase echo directly rather than buffering the whole page, so by the time a shortcode callback executes, earlier template output is often already flushed. Comment submission avoids this by getting its own dedicated core-registered route (`$postRoutePattern . '/comment'`); Contact Forms (LPP-003) follows the identical shape for a plugin, gated the same way its admin menu entry is: `include/bootstrap.php` registers `/contact-form/{id}/submit` only `if (in_array('contact-forms', $activePlugins, true))`, constructing `ContactFormSubmissionHandler` straight from `$kernel`'s own already-existing components (it exists by this point in the file). If your plugin needs to process a public POST with a redirect afterward, follow this pattern rather than assuming a route-registration hook exists.

### Editor

| Name | Type | Args | Fires in |
|---|---|---|---|
| `registered_editors` | filter | `array $builtIn` (`{value, label}[]`, one per `ContentFormat`) | [`EditorPreferenceService`](../app/Services/EditorPreferenceService.php)`::registeredEditors()` — advertise an additional authoring-UI choice. Content is still always *stored* as one of the three `ContentFormat` cases (Markdown/HTML/Plain); this only affects which editor UI is offered, not a new storage format. |
| `lp_emoji_dataset` | filter | `array $dataset` (`{emoji, name, category, keywords}[]`) | Emoji Picker plugin (LPP-006) — `EmojiPickerService::dataset()`, applied to the bundled curated CLDR subset (`content/plugins/emoji-picker/data/emoji.php`) before it's embedded in the editor container's `data-emoji-dataset` attribute. Extend or replace it entirely — e.g. to load the full CLDR set, add another language's keywords, or add custom entries. |
| `lp_emoji_picker_enabled` / `lp_emoji_picker_editor_enabled` / `lp_emoji_picker_data` | filter | `bool $enabled` / `bool $enabled, string $editor` (`'wysiwyg'`\|`'markdown'`) / `array $default` (`{dataset, defaultCategory, recentLimit}`) | Same plugin — decoupling facades the editor-hosting admin views (`posts/new.php`, `pages/new.php`, `downloads/add-new.php`) call through `lp_emoji_picker_enabled()`/`lp_emoji_picker_editor_enabled()`/`lp_emoji_picker_data()` ([`include/helpers.php`](../include/helpers.php)) instead of a direct `EmojiPickerService` reference, mirroring `lp_fontawesome_enabled`/`lp_fontawesome_css_urls`'s identical reasoning. |
| `lp_emoji_picker_trigger_html` | filter | `string $html, array $args` (`label?`, `target?`) | Same plugin — backs the `lp_emoji_picker_button(array $args = [])` template tag, for rendering a self-contained trigger button outside the default editor toolbars. `comment_form()` (`include/comment-functions.php`) is this filter's first real caller, next to every comment/reply textarea; the dialog itself is `assets/js/emoji-picker.js`, a small standalone public script distinct from the admin editor's own bundle, loaded only when `lp_emoji_picker_enabled()` is true (see `FooterAssets::render()`). Returns `''` when the plugin is inactive/disabled, always safe to call unconditionally. |
| `lp_emoji_inserted` | action | `string $emoji, int $userId` | Same plugin — fired from the `emoji_picker_record_recent` AJAX sub-action (core, in each editor-hosting admin view — not the plugin itself, since "recently used" persistence is `UserService::addRecentEmoji()`'s job) whenever an insert is recorded to that user's recently-used list. |

### Icons

| Name | Type | Args | Fires in |
|---|---|---|---|
| `lp_fontawesome_enabled` | filter | `bool $enabled` | Font Awesome plugin — backs the `lp_fontawesome_enabled()` template tag ([`include/helpers.php`](../include/helpers.php)). Falls through to `false` when the plugin is inactive/disabled, so a theme can call it unconditionally with no `function_exists()`/"is this plugin active" guard of its own. |
| `lp_fontawesome_enqueue` | action | none | Font Awesome plugin — backs the `lp_fontawesome_enqueue()` template tag, called from a theme's `header.php` (or anywhere before it) when the theme's own markup uses `lp_icon()`/hand-written `fa-*` classes outside the `[icon]` shortcode, so the plugin's own per-request diagnostics can attribute the load to it. Doesn't itself control whether the stylesheet loads — that's gated purely on the plugin's "enabled" setting. |
| `lp_icon` | filter | `string $html, string $name, array<string, mixed> $args` | Font Awesome plugin — backs the `lp_icon(string $name, array $args = [])` template tag, rendering one icon's `<i>` markup directly from PHP (e.g. `lp_icon('camera', ['label' => 'Camera'])`). `$args` accepts `style`, `size`, `rotate`, `flip`, `animation`, `color`, `class`, `label` — see `FontAwesomeService::icon()`. Returns `''` when no icon plugin is active/enabled, always safe to call unconditionally from theme markup. |
| `lp_register_icon_pack` | action | `string $key, array<string, mixed> $config` | Font Awesome plugin — backs the `lp_register_icon_pack(string $key, array $config)` template tag, for registering an additional icon pack (e.g. a custom SVG set) alongside Font Awesome's own `fa` pack. |

### Application lifecycle & updates

| Name | Type | Args | Fires in |
|---|---|---|---|
| `register_routes` | action | `Router $router` | `include/bootstrap.php`, after every core route and before the catch-all page route. A plugin adds its own public endpoints with `$router->post('/my-plugin/endpoint', $handler)`; a route added any later never matches, because the catch-all page route claims the path first. Visitor Stats uses it for its view-count beacon. |
| `cache_response_ready` | action | `string $body, array $tags, int $lifetime` | `index.php`, after the cache headers are applied to a cacheable 200 response and before it is sent. A cache plugin stores the page here; `headers_list()` then holds the headers to replay with it. Not fired for responses that are not cacheable, so a listener never has to repeat that check. The Page Cache plugin is its listener. |
| `plugin_activated` | action | `string $slug` | `PluginsController`, when a plugin is switched on. The plugin itself isn't loaded yet, so only other plugins and core hear it. |
| `plugin_deactivated` | action | `string $slug` | `PluginsController`, when a plugin is switched off. The plugin is still loaded for this request, so it can clean up after itself. |
| `lumora_press_loaded` | action | none | The very last line of [`include/bootstrap.php`](../include/bootstrap.php), after routes are registered and the CSP header is set — the closest equivalent to WordPress's `init`/`wp_loaded`. The natural place for a plugin's own late setup that needs everything else already in place. |
| `admin_loaded` | action | `User $user` (the signed-in user) | [`admin/index.php`](../admin/index.php), on every admin page load after the user is authenticated and stamped active, before the screen renders. For small, cheap housekeeping a plugin would otherwise want a cron for; cache anything expensive, and catch your own exceptions so a failure never breaks the page. Lumora Sweep uses it for its clean-up reminder. |
| `lumora_press_before_update` | action | `string $fromVersion, string $toVersion` | [`UpdateService`](../app/Services/UpdateService.php)`::install()`, right after the maintenance lock is acquired, before backups start. |
| `lumora_press_after_update` | action | `string $fromVersion, string $toVersion, UpdateStatus $status` | Same method, fired on **both** the success path and the failure/rollback path — check `$status` to tell them apart. Also fired by `UpdateService::discardUnfinishedInstall()` when an administrator discards an interrupted update (`RolledBack` if its files had already been applied, otherwise `Failed`). |
| `lumora_press_before_plugin_update` | action | `string $slug, string $fromVersion, string $toVersion` | [`UpdateService`](../app/Services/UpdateService.php)`::beginInstall()` for a bundled-plugin-only update (Plugins screen &rsaquo; Update). The versions are the plugin's, not core's; the two core update actions above never fire for a plugin-only update. |
| `lumora_press_after_plugin_update` | action | `string $slug, string $fromVersion, string $toVersion, UpdateStatus $status` | `UpdateService::continueInstall()`, when a bundled plugin update finishes — on success **and** on failure/rollback, like `lumora_press_after_update` (including when an interrupted plugin update is discarded). Core uses it to purge the page cache on success. |
| `lumora_press_before_theme_update` | action | `string $slug, string $fromVersion, string $toVersion` | [`UpdateService`](../app/Services/UpdateService.php)`::beginInstall()` for a bundled-theme-only update (Appearance &rsaquo; Themes &rsaquo; Update). The versions are the theme's, not core's; neither the core nor the plugin update actions fire for it. |
| `lumora_press_after_theme_update` | action | `string $slug, string $fromVersion, string $toVersion, UpdateStatus $status` | `UpdateService::continueInstall()`, when a bundled theme update finishes — on success **and** on failure/rollback (including when an interrupted theme update is discarded). |
| `update_check_completed` | action | `array $release` (the latest release: `latest_version`, `plugins`, `themes`, …) | [`GitHubReleaseProvider`](../app/Services/GitHubReleaseProvider.php)`::checkNow()`, after GitHub answered and the result was cached. It fires whenever any screen runs the update check (Dashboard, Maintenance &rsaquo; Updates, Plugins, Themes), never on a failed check. Core listens to tell administrators about a new version, once per version. |
| `wordpress_importer_request_seconds` | filter | `float $seconds` (default `15.0`, minimum `1.0`) | Maintenance &rsaquo; Import (`admin/views/maintenance/import.php`). How long one WordPress Importer request keeps running stages before it answers and the page's script asks for the next step. Lower it on a host with a short request timeout; raise it where timeouts are generous. The Media stage stops at this limit and resumes from its own cursor; other stages always finish once started. |

### Widgets

A plugin adds a widget type with `register_widget($type, $label, $render)`. Plugin files load before the widget registry exists, so call it from a `lumora_press_loaded` listener; saved assignments are matched to a type by name when the widget renders, so registering that late is safe. `$render` receives the widget's saved `array $settings` and echoes its markup.

| Name | Type | Args | Fires in |
|---|---|---|---|
| `widget_settings_fields` | filter | `array $fields, string $widgetType` | Appearance › Widgets ([`admin/views/appearance/widgets.php`](../admin/views/appearance/widgets.php)) when it draws a widget's settings form, and [`WidgetsController`](../app/Controllers/Admin/WidgetsController.php)`::updateWidget()` when it saves one. `$fields` is the core field list for that type (only a Title field for a type core doesn't know). A listener for its own `$widgetType` returns the full replacement list and returns `$fields` untouched for every other type. Each field is `['key' => string, 'label' => string, 'type' => string, 'options' => array<string, string>, 'empty_label' => string, 'hint' => string]`, where `type` is `text`, `number`, `checkbox`, `select`, `textarea`, `code`, `wysiwyg`, or `image` (a Media Manager picker that saves the chosen item's id as a whole number, `0` for none, so look the file up with `MediaService::find()` when rendering); `options` and `empty_label` (the text of a select's blank first option, `(None)` by default) apply to `select`. Only the declared keys are saved (a checkbox as `'1'`/`'0'`, everything else trimmed), so validate the values again when rendering. Every widget also gets an "Extra CSS classes" field automatically, stored as `css_class` and added to the widget's wrapper by `WidgetManager::renderSidebar()` after the render callback returns, so a widget needs no code of its own for it. |

### Navigation menus

| Name | Type | Args | Fires in |
|---|---|---|---|
| `nav_menu_tree` | filter | `array $tree, string $location` | `nav_menu()` ([`include/menus.php`](../include/menus.php)), before rendering. `$tree` is a list of `['item' => array, 'children' => array]` nodes (the shape `MenuManager::itemTree()` returns, hidden items already removed); an item needs at least `label` and `url`, and may carry `target`, `rel`, `titleAttribute`, and `cssClass`. Return the tree with nodes added, removed, or reordered; return `[]` to render nothing. |
| `nav_menu_item_classes` | filter | `array<int, string> $classes, array $item, string $location, int $depth` | `nav_menu()`, once per item. `$depth` is 0 for top-level items. Classes are escaped when written out. |
| `nav_menu_html` | filter | `string $html, string $location` | `nav_menu()`, on the finished `<ul>` just before it's echoed. Return trusted HTML — escape anything you add. |
| `nav_menu_created` | action | `string $menuId, array $menu` (`name`, `items`) | [`MenusController`](../app/Controllers/Admin/MenusController.php): Create Menu and Duplicate on Appearance &rsaquo; Menus. |
| `nav_menu_updated` | action | `string $menuId, array $menu` | `MenusController`, after any other change to one menu from Appearance &rsaquo; Menus: rename, adding/editing/hiding/removing an item, or reordering. |
| `nav_menu_deleted` | action | `string $menuId` | `MenusController::deleteMenu()`. |
| `nav_menu_locations_updated` | action | `array<string, string> $assignments` (location ⇒ menu id) | `MenusController`, after Save Locations and after deleting a menu (which unassigns it). |

These actions fire for changes made on Appearance &rsaquo; Menus only; an import (Maintenance &rsaquo; Import, or the WordPress Importer) writes menus without firing them.

**Plugin menu item types.** A plugin can add its own panel to the "Add Menu Items" column, next to Pages, Posts, Categories, and Tags:

```php
register_nav_menu_item_type('downloads', 'Downloads', static function (): array {
    return [
        ['id' => 12, 'label' => 'Wallpapers', 'url' => site_url('downloads/wallpapers')],
        ['id' => 13, 'label' => 'Icons', 'url' => site_url('downloads/icons'), 'depth' => 1],
    ];
});
```

The type id must be 1–40 lowercase letters, digits, hyphens, or underscores. The callback runs when the screen renders and again when items are added; only entries it still returns can be added, so a forged id in the form is ignored. Each chosen entry becomes an ordinary menu item holding its label and URL at that moment, like the built-in panels, so a later change to your content doesn't update items already in a menu. `depth` (optional) only indents the checkbox list. Register the type from your plugin's bootstrap file; if the plugin is deactivated, its panel disappears and items already added stay.

### Content export

| Name | Type | Args | Fires in |
|---|---|---|---|
| `export_formats` | filter | `array<int, ExportFormatWriter> $writers` | [`ExportFormatRegistry`](../app/Services/Export/ExportFormatRegistry.php)'s constructor, each time Maintenance &rsaquo; Export loads. Core passes its two writers (`lumora_press`, `wxr`); return the list with your own writer added (or one removed/replaced). Anything that isn't an `ExportFormatWriter` is ignored. See [Content Export API](#content-export-api) below. |

### Search

| Name | Type | Args | Fires in |
|---|---|---|---|
| `search_criteria` | filter | `SearchCriteria $criteria` | [`SearchService::search()`](../app/Services/SearchService.php), first. Return a (new, it's immutable) `SearchCriteria` to change the query, filters, sort, or page. Anything else is ignored. |
| `search_providers` | filter | `array<string, callable> $providers` | `SearchService::providers()`. Keyed by content type; core registers `post`, `page`, `category`, `tag`, `author`. See [Search API](#search-api). |
| `search_result_type_labels` | filter | `array<string, string> $labels` | `SearchService::typeLabels()` and the `search_result_type_label()` template tag. Add a display label for your own type. |
| `search_result_score` | filter | `float $score, SearchResult $result, SearchCriteria $criteria` | `SearchService::search()`, once per candidate before sorting. Return the new relevance score. |
| `search_results` | filter | `array<int, SearchResult> $results, SearchCriteria $criteria` | `SearchService::search()`, on every candidate before sorting and pagination. Add, remove, or replace results; anything that isn't a `SearchResult` is dropped. |
| `search_filter_params` | filter | `array<int, string> $names` | `SiteController::search()`. Query-string parameter names your filter reads; their values reach providers as `$criteria->extra[$name]`. Core's own names (`q`, `paged`, `type`, `category`, `tag`, `author`, `from`, `to`, `sort`) can't be claimed. |
| `search_cache_enabled` | filter | `bool $enabled, SearchCriteria $criteria` | `SearchService::search()`. Return `false` to skip the saved-results cache for this search, e.g. when your provider's results differ per visitor. See [Search API](#search-api). |
| `search_filter_fields` | action | `SearchCriteria $criteria` | `search_filters_form()` ([`include/search-functions.php`](../include/search-functions.php)), inside the form after core's fields. Echo your own inputs, escaped. |

### Cache

| Name | Type | Args | Fires in |
|---|---|---|---|
| `cache_drivers` | filter | `array<string, CacheDriverInterface> $drivers` | `include/bootstrap.php`, once, after plugins load. Add a driver keyed by a lowercase slug (`a-z`, `0-9`, `_`, `-`); it appears in Settings › Performance › Cache's driver select, and automatic detection picks the first plugin driver whose `isAvailable()` is true when LiteSpeed isn't. The built-in `litespeed` and `null` drivers can't be replaced, and entries that aren't a `CacheDriverInterface` are dropped. |
| `cache_diagnostics` | filter | `array<string, scalar> $rows, CacheManager $cache` | `admin/views/settings/performance/cache.php`. Return label ⇒ value rows to show in a Diagnostics panel, such as a CDN's connection status. |

## Cache API

`$kernel->cache` is the [`CacheManager`](../app/Core/Cache/CacheManager.php). Lumora Press has no page cache of its own; it sends cache headers and tells an external cache (LiteSpeed, or a driver a plugin registers) what to forget.

- **Marking a response cacheable.** A route opts in with `markPageCacheable(array $tags, string $contentType)`. `$contentType` is one of `CacheManager::CONTENT_TYPES` (`home`, `pages`, `categories`, `tags`, `archives`, `search`), which the administrator can switch off individually; any other string is always allowed. Call `disableCaching()` to veto a response, for example when it shows something visitor-specific.
- **Automatic veto.** Any response that minted a CSRF token (`Csrf::token()` or `Csrf::field()`) is made uncacheable, so a plugin form can't leak one visitor's one-time token to another. The administrator's "Never Cache" path list is applied on top.
- **Purging.** `purgeUrl()`, `purgeUrls()`, `purgeTag()`, `purgeTags()` and `purgeAll()` send the purge through the active driver and add it to the Recent Purges log. A URL purge takes the full URL path, including a subdirectory install's base path. Core does the purging for you, so most plugins never need to: saving a draft or private post or page, or an unapproved comment, purges nothing; an approved comment purges only the `posts` tag and its page's `page_{id}` tag, unless a widget that may show comments is placed (Recent Comments, Statistics, or any widget a plugin registers), in which case it purges everything; every other post, page, category, tag, media, user, and comment-deletion hook, and every `option_changed` that isn't housekeeping, purges everything. Cacheable pages carry the tags `posts` (every listing and archive), `page_{id}`, `category_{id}`, `tag_{id}`, `author_{id}`, and `search`. With "Show cache tags in a response header" on, they're also sent as `X-Lumora-Cache-Tags`. The `max-age` browsers get can be shorter than the server's lifetime (`s-maxage`).
- **Writing a driver.** Implement `CacheDriverInterface` (`name()`, `isAvailable()`, `purgeUrl()`, `purgeTag()`, `purgeAll()`) and return it from the `cache_drivers` filter.

```php
add_filter('cache_drivers', static fn (array $drivers): array => $drivers + ['varnish' => new VarnishDriver()]);
```

## Search API

Site search runs one **provider** per content type, merges what they return, and sorts by relevance (or by date/title when the visitor picks that).

- **Adding a content type.** Register a provider with `search_providers`. It's a `callable(SearchCriteria $criteria, SearchQuery $query, int $limit): array` returning at most `$limit` [`SearchResult`](../app/Models/SearchResult.php)s. Give each result your own `type`, a `score` comparable to core's (a strong title match on a post scores roughly 5–15; categories use 1.5–10), and a `url`, which `search_result_permalink()` uses as-is. Name the type with `search_result_type_labels`. Once registered, it appears in the search form's Content type choices and can be switched off on Settings &rsaquo; Search like any core type.
- **Reading the query.** [`SearchQuery`](../app/Services/Search/SearchQuery.php) is the visitor's text already parsed: `phrases` (quoted, required), `terms` (plain words, prefix-matched), and `excluded` (`-word`), all lowercased letters, digits, and underscores only. `plainText()` joins the positive words; `acceptsText($text)` tells you whether a piece of text satisfies the phrases and exclusions; `booleanExpression()` is ready for a MySQL `MATCH … AGAINST (… IN BOOLEAN MODE)` on your own FULLTEXT index, and never contains the visitor's raw operators.
- **Respecting filters.** [`SearchCriteria`](../app/Models/SearchCriteria.php) carries `type`, `category`, `tag`, and `author` (slugs), `dateFrom`/`dateTo`, `sort`, and `extra`. Core already skips your provider when the visitor picked a different content type; for the other filters, return `[]` if your content can't match them (for example `$criteria->hasContentFilters()` when your items have no date or author).
- **Custom filters.** Name your query-string parameter with `search_filter_params`, render its input with the `search_filter_fields` action, and read the value from `$criteria->extra` in your provider (or in `search_results` to narrow everyone's results).
- **Exclusions.** Settings &rsaquo; Search's content-type, category, and page exclusions are stored as the options `search_excluded_types`, `search_excluded_category_ids`, and `search_excluded_page_ids` (comma-separated); `SearchService::excludedTypes()`/`excludedCategoryIds()`/`excludedPageIds()` read them.
- **Saved results.** [`SearchResultCache`](../app/Services/Search/SearchResultCache.php) (`SearchService::resultCache()`) keeps what the providers found, per search, as JSON files in `storage/cache/search/` for `search_cache_lifetime` seconds (default 300; options `search_cache_enabled` and `search_cache_lifetime`). It sits before the `search_result_score`/`search_results` filters, so those still run on every search, but your provider is skipped on a hit, so results must not depend on who is asking (or return `false` from `search_cache_enabled`). The key covers the query, filters, `$criteria->extra`, registered provider types, and the matching, weighting, and exclusion settings. Core clears the cache when a post, page, category, or tag is saved or deleted and when a `search_*` option changes; call `clear()` yourself if your own content type changes.
- **Index upkeep.** [`SearchIndex`](../app/Services/Search/SearchIndex.php) (`SearchService::index()`) backs the Search Index panel: `diagnostics()` reports on the FULLTEXT indexes, `runStage()` runs one of the rebuild `STAGES` (`posts`, `pages`, `word_list`, `finish`) statelessly, `rebuildAll()` runs them all, and `runIfDue()` performs the scheduled refresh (option `search_index_schedule`: `off`, `daily`, `weekly`, `monthly`) after the response has been sent. `search_index_last_run` (JSON) records the last run.
- **Tag and category weight.** The `search_taxonomy_weight` option (0, 1, 2, or 4) adds that much to a post's score per searched word that a tag or category name on it starts with (`SearchService::applyTaxonomyWeight()`), applied inside the core post provider, so it also feeds the cache.
- **Word list, fuzzy and partial matching.** [`SearchVocabulary`](../app/Services/Search/SearchVocabulary.php) (`SearchService::vocabulary()`) holds the words from public post/page titles and category, tag, and author names, kept current from `post_saved`/`page_saved`/`category_saved`/`tag_saved` and rebuilt on Settings &rsaquo; Search. When the administrator turns on partial or fuzzy matching, each plain term arrives in your provider with `$query->alternatives[$term]` filled in (words containing it, or a letter or two away); `booleanExpression()` already includes them. `$vocabulary->addText($text)` adds your own content's words, so "Did you mean?" can suggest them too.
- **Visibility.** [`PublicContent`](../app/Services/Search/PublicContent.php)`::postWhere()`/`pageWhere()` are the SQL conditions for "visible to a signed-out visitor" that every core search query uses. Posts and pages match with MySQL/MariaDB FULLTEXT indexes, which the database keeps current on every save. Only content a signed-out visitor could open is ever returned, suggested, or used to check a "Did you mean?" correction.
- **Suggestions and statistics.** `/search/suggestions?q=` returns `{"suggestions": [titles]}` for the search box script (`SearchService::suggestTitles()`); it never includes other visitors' searches. [`SearchStatistics`](../app/Services/Search/SearchStatistics.php) (`SearchService::statistics()`) records signed-out visitors' first-page searches as counts only; `publicPopular()` is the subset safe to show visitors (searched at least `PUBLIC_MIN_SEARCHES` times, and found something).
- **Live search and the search box panel.** `/search/live?q=` returns `{"results": [{type, title, url, date, thumbnail}], "total": n}` (`SearchService::liveResults()`, so plugin providers and every search filter apply); `/search/panel` returns the signed-in user's recent searches (`UserService::getRecentSearches()`), popular searches, and a token for `POST /search/history/clear`. A search-page request carrying `X-Lp-Search-Refine: 1` (sent by the in-place results for filter, sort, and page changes) isn't counted as a new search. After swapping in new results, the script dispatches a bubbling `lp:content-updated` DOM event on `main.lp-main`, for plugin scripts that enhance result markup.

```php
add_filter('search_providers', static function (array $providers): array {
    $providers['recipe'] = static function (SearchCriteria $criteria, SearchQuery $query, int $limit): array {
        if ($criteria->hasContentFilters()) {
            return [];
        }

        return array_map(
            static fn (array $recipe): SearchResult => new SearchResult(
                type: 'recipe',
                id: $recipe['id'],
                title: $recipe['title'],
                slug: $recipe['slug'],
                excerpt: $recipe['summary'],
                featuredImageId: null,
                publishedAt: null,
                score: 5.0,
                url: site_url('recipes/' . $recipe['slug']),
            ),
            my_recipes_matching($query->plainText(), $limit),
        );
    };

    return $providers;
});

add_filter('search_result_type_labels', static fn (array $labels): array => $labels + ['recipe' => 'Recipe']);
```

## Comments API

Everything a plugin can do with comments, in one place. Every hook below also appears in the reference tables above; this section shows how they fit together.

### Reaching comment data

Inside any hook callback, `ActiveKernel::instance()->comments` is the [`CommentService`](../app/Services/CommentService.php): `findById()`, `updateStatus()` (fires `comment_status_changed`), `delete()` (fires `comment_deleted`), and the metadata methods below. Comment objects ([`Comment`](../app/Models/Comment.php)) are read-only; exactly one of `postId`/`pageId` is set, and `guestEmail` holds the commenter's real address whether they were signed in or not.

### Adding fields and storing extra data

1. Add inputs to every comment and reply form with the `comment_form_fields_after` filter (it receives the form's `$formId`, so give your inputs unique ids like `$formId . '-rating'`).
2. In a `comment_posted` listener, read your field from `$_POST` and save it with `CommentService::setMeta(int $commentId, string $key, ?string $value)`. Passing `null` removes the key.
3. Read it back with `metaValue()`, `metaForComment()`, or `metaForComments(array $ids)` (one query for a whole thread), and show it with the `comment_content_html` filter.

Meta is deleted with its comment, including when a whole post or page is permanently deleted (moving one to the Trash keeps its comments and their meta). The Settings › Privacy erasure tool does not touch it, so avoid storing personal data in comment meta, or give site owners your own way to remove it and say so in your plugin's privacy notes.

```php
use LumoraPress\Core\ActiveKernel;

add_filter('comment_form_fields_after', static fn (string $html, $content, $user, $parentId, string $formId): string
    => $html . '<p class="lp-field"><label for="' . esc_attr($formId) . '-mood">Mood</label>'
        . '<input type="text" id="' . esc_attr($formId) . '-mood" name="mood"></p>');

add_action('comment_posted', static function ($comment): void {
    $mood = trim((string) ($_POST['mood'] ?? ''));

    if ($mood !== '') {
        ActiveKernel::instance()->comments->setMeta($comment->id, 'mood', mb_substr($mood, 0, 50));
    }
});

add_filter('comment_content_html', static function (string $html, $comment): string {
    $mood = ActiveKernel::instance()->comments->metaValue($comment->id, 'mood');

    return $mood === null ? $html : $html . '<p class="my-mood">Mood: ' . esc_html($mood) . '</p>';
});
```

### Spam detection and moderation rules

A new comment's status is decided in this order: the built-in checks (Settings › Discussion's blocklists, link limit, and approval rules), then Akismet if it's on, then `comment_is_spam`, then `comment_moderation_status`.

- **Spam detection providers** use `comment_is_spam`: return `true` to mark the comment Spam. It can only push toward Spam.
- **Custom moderation rules** use `comment_moderation_status`: return `CommentStatus::Approved`, `::Pending`, or `::Spam` to decide the outcome, for example holding every comment that mentions a competitor, or approving comments from a trusted mailing list. Its `$data` array carries the post or page, the commenter's details, the text, and the IP address.

### Reacting to moderation

- `comment_status_changed` fires on every status change with the reloaded comment and its previous status. Check `$comment->status === CommentStatus::Approved && $previousStatus !== CommentStatus::Approved` to act on approvals only.
- `comment_deleted` fires after a permanent delete, with the comment id.

### Notifications

- Put a message in a signed-in user's admin Notifications inbox with `NotificationService::notify()`, or reach everyone who has a capability with `notifyUsersWithCapability($users, 'manage_options', $type, $message, $url)` (see Service layer below). A user who muted that type on My Profile is skipped, so a muted type never raises the unread count.
- **Declare your types** with `register_notification_type($type, $label, $actionLabel = '', $icon = '', $capability = '', $description = '')`, called from your plugin's main file. The label and icon show on the Notifications screen and in its type filter; `$actionLabel` ("Review comments", "View update") becomes a button beside "Mark as read" that opens the notification's URL and marks it read; `$capability` is needed to open that page and to see the mute option (a viewer without it is told the page is no longer available instead of getting a "forbidden" error); `$description` is the sentence next to the mute checkbox. An unregistered type still displays, as its raw name with no button and no mute option.
- To keep one running notice up to date instead of adding another each time (a burst of messages), look it up with `NotificationService::findUnreadOfType($userId, $type)` and rewrite it with `updateUnread($id, $userId, $message, $url)`. Only an unread notice is rewritten, so reading it ends the group. Skip a user who muted the type (`mutedTypes($userId)`), since the mute is only applied by `notify()`.
- Send the viewer to the exact page that handles the notice (a filtered list, the specific edit screen), not a general screen. A link to an admin edit screen of a deleted post or page is explained on the Notifications screen rather than opened.
- **Notification providers** listen for `notification_created` (`int $userId, string $type, string $message, string $url`), which fires for every in-app notification that is actually stored, core's and other plugins', so you can relay them to chat, push, or an email digest.
- Core's types: `comment_reply`, `comment_mention`, `comment_on_your_content`, `comment_on_watched`, `comment_approved` (a held comment of yours was approved), `comment_moderation`, `comment_reported`, `post_pending_review` and `page_pending_review` (to users who can edit others' posts), `post_review_outcome` and `page_review_outcome` (to the author when a pending item is published, scheduled, or returned to Draft), `update_available` (once per new core, plugin, or theme version), `mail_failed` (at most one an hour), `registration_awaiting_approval`, and `registration_paused`.

### Reactions

Add, remove, or reorder emoji reactions with `comment_reaction_types`. A new type is stored and counted like the built-in ones; one reaction per person per comment still applies.

```php
add_filter('comment_reaction_types', static function (array $types): array {
    $types['clap'] = ['emoji' => '👏', 'label' => 'Applause'];

    return $types;
});
```

### Replacing the comment system

A plugin that provides its own commenting system (a hosted comments service, say) returns that section's HTML from `comments_template_html`. The built-in section, including the theme's `comments.php` and everything core adds through the `comments_template` action, is then skipped for that post or page. The filter receives the same `$vars` the theme passes to `comments_template()` (`post` or `page`, `current_user`, ...), so you can return `null` to fall back to the built-in comments where you don't want to take over. Any third-party script you load still needs its domain added to the Content-Security-Policy through the `csp_directives` filter.

## Content Export API

Maintenance &rsaquo; Export builds one format-neutral snapshot of the site and hands it to whichever format the admin picked, so a plugin can add a format (Ghost JSON, Markdown with front matter, and so on) without reading any site data itself.

- **The payload.** [`ContentExportService`](../app/Services/ContentExportService.php)`::build(ExportOptions)` returns an [`ExportContent`](../app/Services/Export/ExportContent.php): the site's name/URL/uploads URL plus `users`, `categories`, `tags`, `folders`, `media` (with `mediaFiles` giving each item's path relative to the uploads folder and its MIME type), `pages` (parents first), `posts`, `comments` (parents first), `menus`, `menuLocations`, and `widgets`. The objects are the same `Imported*` classes the import layer uses (`app/Services/Import/`); every id in them (author, featured image, category, a comment's post/page/parent) is the exporting site's own id, and each object's `externalId` is that id as a string. Trashed content, spam comments, passwords, and commenters' IP addresses/user agents are never included.
- **Writing a format.** Implement [`ExportFormatWriter`](../app/Services/Export/ExportFormatWriter.php): `id()`, `label()` and `description()` (shown on the Export screen), `supportedContentTypes()` (any of the `ExportOptions::POSTS`/`PAGES`/`USERS`/`MEDIA`/`COMMENTS`/`MENUS`/`WIDGETS` constants — the screen disables the rest for your format), `bundlesUploads()` (whether "Include uploaded files" applies), `mimeType()`, `downloadFileName(ExportContent)`, `write(ExportContent, ExportOptions): string` (write the file and return its absolute path; the Export screen streams it once and deletes it), and `notices()` (plain-text notes from the last `write()` about anything your format couldn't carry, listed to the admin after the export — return `[]` if nothing was lost). `ExportOptions` arrives already narrowed to what your writer supports. Throw a `RuntimeException` with a user-readable message if writing fails. Register it with the `export_formats` filter:

```php
add_filter('export_formats', static function (array $writers): array {
    $writers[] = new MyGhostJsonWriter(LUMORA_ROOT . '/storage/exports');

    return $writers;
});
```

- **Building in steps.** A format that bundles files can also implement [`StagedExportFormatWriter`](../app/Services/Export/StagedExportFormatWriter.php): `begin()` starts the file and returns a JSON-safe state (including `total`, `cursor`, and `fileName`), `addBatch()` does the next batch and returns the updated state, and `finish()` returns the finished path and sets `notices()`. When "Include uploaded files" is ticked, the Export screen calls these across several requests and shows progress in place; a format without the interface is built by one `write()` call. The state is kept in a file under `storage/exports/` between requests.
- **The Lumora Press format.** [`ExportManifest`](../app/Services/Export/ExportManifest.php) defines `manifest.json` (`format: "lumora-press-content-export"`, `format_version: 1`) and is the only code that encodes or decodes it; [`LumoraPressZipWriter`](../app/Services/Export/LumoraPressZipWriter.php) stores it at the ZIP root with media under `uploads/{relative path}`. The importer ([`LumoraPressExportSource`](../app/Services/Import/LumoraPressExportSource.php) + [`LumoraPressImportService`](../app/Services/Import/LumoraPressImportService.php)) records everything in `ContentImportRegistry` under the source `lumora_press_export`, with external ids of the form `{site key}:{id}` (the key is derived from the exporting site's URL).

## Plugin structure & lifecycle

A plugin lives in its own directory under `content/plugins/{slug}/`, with a main file that **must** be named `{slug}.php` — `PluginManager::load()` requires exactly `content/plugins/{slug}/{slug}.php`.

### Plugin file header

Mirrors a theme's `style.css` header, as a plain block comment (not a docblock) right after the file's own `@package`/`@subpackage`/etc. docblock and `declare(strict_types=1);`:

```php
<?php

/**
 * The <Name> plugin's main file: plugin metadata header and bootstrap.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Your Name
 * @copyright Copyright (c) 2026 Your Name
 * @license GPL-3.0-or-later
 * @link https://example.com
 * @since 1.0.0
 */

declare(strict_types=1);

/*
 * Plugin Name: My Plugin
 * Plugin URI: https://example.com/my-plugin
 * Description: A short description of what this plugin does.
 * Version: 1.0.0
 * Author: Your Name
 * Author URI: https://example.com
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Tags: comma, separated, tags
 * Requires at least: 0.6.0
 * Requires PHP: 8.3
 * Requires Plugins: some-other-plugin-slug
 */

namespace LumoraPress\Plugins\MyPlugin;

require_once __DIR__ . '/src/MyPluginService.php';

add_action('head_assets', static function (): void {
    // ...
});
```

`Requires Plugins:` is a comma-separated list of the folder names of plugins yours needs. The Plugins screen lists them under Dependencies, refuses to activate your plugin until each one is installed and active, and refuses to deactivate one of them while your plugin is active. Bulk activation activates the selected plugins in dependency order, so a plugin and the plugin it needs can be activated together; bulk deactivation works the same way in reverse. The checks live in [`PluginDependencies`](../app/Core/Plugin/PluginDependencies.php). A plugin activated some other way (for example, by editing the active-plugins option directly) is still loaded, so a plugin should still check for a dependency's functions or classes before calling them. Also parsed but not header fields: `screenshots`/ `readmeFile`/`changelogFile` are detected automatically from files present in the plugin directory (a `README.md`/`CHANGELOG.md` and any `screenshot*`/`preview*` image), the same convention themes use.

### Discovery & loading

[`PluginManager::discover()`](../app/Core/PluginManager.php) globs every subdirectory of `content/plugins/` — any directory is a candidate plugin regardless of whether it's active. `PluginManager::load($slug)` then `require_once`s that plugin's main file directly; `loadActive()` loops this over the site's configured list of active plugin slugs. There's no manifest file and no class-based entry point — the plugin file's top-level (module-scope) code *is* its init logic, since PHP has no separate "plugin activation" phase distinct from "the file was required."

**Plugin main files load before `Kernel` exists.** `include/bootstrap.php` requires active plugins before it builds `$kernel` — so a plugin's top-level code cannot reach `$kernel`'s services directly at load time. It can only register hook callbacks (closures), which will run later once services do exist, or defer real work into something that receives `$kernel` from its own caller (Dummy Content's admin-view integration does this — it's handed `$kernel` by the core view it's embedded in, rather than fetching it itself). Font Awesome's approach — a plugin-owned singleton service class (`FontAwesomeService::instance()`) that hook callbacks delegate to — is the more common pattern for a plugin with its own real logic.

A `content_html`-filter callback (or any other hook that fires during a real public request, well after `$kernel` exists) still can't reach `$kernel`'s services just by virtue of running later — the closure was registered at load time, before `$kernel` existed, so it has no reference to it. For hook logic that genuinely needs Kernel-only services (a real DB-backed service like `FolderService`/`MediaService`, not config — Font Awesome's own hooks need no DB access, hence the singleton pattern above being enough for it), open a second, independent `Database::connect()` from `config/config.php`'s own credentials instead — the same "a plugin can talk to a database Kernel doesn't already expose" approach `WordPressSource` (LPP-004) uses for its *source* WordPress database, just pointed at this site's own database. `DownloadsShortcode` (LPP-007, `wordpress-importer` plugin's `[sdm_show_dl_from_category]`) does exactly this on `content_html`, gated behind a cheap `str_contains()` check first so the connection is only ever opened on the rare page that actually needs it. The Downloads plugin's own `[lumora_downloads]` shortcode (LPP-008, a distinct class of the same name in a different namespace) and Contact Forms' `ContactFormShortcode` (LPP-003) both follow the identical pattern for their own `content_html` registration.

**Failure handling.** `PluginManager::load()` catches anything thrown while a main file is required, drops the hooks that file had registered, lists it in `failures()`, and carries on. `PluginManager::loaded()` is what actually loaded, so gate screens and routes on it rather than on the saved `active_plugins` option. A fatal error raised in a file under `content/plugins/{slug}/` or `content/themes/{slug}/` is recorded against that slug and emailed to the administrator; recovery mode then leaves it unloaded for that administrator. Activating a plugin requires its main file once before saving it, in a request where other plugins are already loaded, so avoid declaring functions or classes that could collide. Activating a theme runs its `functions.php` in place of the current theme's on the following request.

**Removing data on deletion.** A plugin supports the "Also delete this plugin's data" option by shipping `uninstall.php` in its folder, returning:

```php
return [
    'erases' => 'All widgets you created and the plugin settings.', // shown to the administrator
    'backup' => 'To keep a copy, make a database backup first.',    // or null when there is nothing worth keeping
    'run' => static function (\LumoraPress\Core\Plugin\UninstallContext $context): void {
        $context->emptyTables('my_widgets');
        $context->deleteOptions('my_plugin_settings');
        $context->removeStorage('my-plugin');
    },
];
```

Only that file is loaded, not the plugin's main file, and it runs while the plugin is inactive, so don't declare functions or classes in it or rely on the plugin's own classes. [`UninstallContext`](../app/Core/Plugin/UninstallContext.php) offers `emptyTables()` and `clearUserColumn()` (names without the table prefix), `deleteOptions()`, `deleteNotifications($type)`, `removeStorage()` (paths relative to `storage/`), and the `$database`, `$tablePrefix`, and `$config` properties. Database changes run in one transaction and files are removed after it commits; if anything throws, the plugin's files are kept. Make the routine safe to run twice. Empty a table that a core migration created rather than dropping it, or a reinstall won't get it back.

**There is no activation/deactivation hook.** Toggling a plugin active/ inactive (Plugins admin screen) just adds or removes its slug from the active-plugins option list; nothing fires a lifecycle event a plugin can hook to run setup/teardown code. If your plugin needs first-load setup (creating its own database table, say), do it defensively on every load rather than expecting an activation hook to exist.

## Service layer

Every piece of business logic lives in a focused service class, constructed once in [`include/bootstrap.php`](../include/bootstrap.php) and exposed on `LumoraPress\Core\Kernel` (`$kernel->posts`, `$kernel->pages`, `$kernel->categories`, `$kernel->tags`, `$kernel->comments`, `$kernel->media`, `$kernel->users`, and so on — see the [README](../README.md)'s Architecture section for the full list and what each one owns).

A plugin only reaches `$kernel` from a context that already has it — inside a hook callback fired from code that was itself given `$kernel` (most core hooks fire from service methods or controllers that don't pass `$kernel` through to the callback), or from an admin view your plugin is embedded into. When a hook callback needs services the hook doesn't hand it, use `\LumoraPress\Core\ActiveKernel::instance()` (e.g. `ActiveKernel::instance()->comments`), which is how the bundled Visitor Stats and Lumora Shield plugins do it. Only call it inside a callback: your plugin's main file runs before the Kernel exists, so calling it at load time throws.

**Table names in SQL.** Values go in as bound parameters (`$database->fetchAll($sql, ['id' => $id])`); a table or column name can't be bound, so it is concatenated into `$sql` and must be safe on its own. A table prefix that comes from anywhere but this site's own `config.php` (a form field, a stored connection, another application's config file) goes through [`TablePrefix`](../app/Core/Database/TablePrefix.php): `TablePrefix::isValid($prefix)` to show an error on a form, `TablePrefix::assertValid($prefix)` (returns the prefix, or throws `InvalidArgumentException`) right where it is used. Only letters, numbers and underscores are accepted, as in WordPress and Lumora Gallery. A name read back from the database itself, such as from `information_schema`, goes through `Database::quoteIdentifier($name)`, which backtick-quotes it.

**Folder names in paths.** A plugin or theme slug, or any other single folder or file name that comes from a request, goes through [`DirectoryName`](../app/Core/Filesystem/DirectoryName.php) before it is joined onto a path: `DirectoryName::isValid($name)` is false for an empty name, a leading dot (`.`, `..`, hidden folders), and any `/`, `\` or NUL byte; `DirectoryName::assertValid($name)` returns the name or throws `InvalidArgumentException`. `PluginRegistry::infoFor()` and `ThemeRegistry::infoFor()` already return `null` for such a slug.

**Loading data for a list of posts.** Lookups such as `$kernel->categories->categoriesForPost($id)`, `$kernel->tags->tagsForPost($id)`, `$kernel->users->findById($id)` and `$kernel->media->find($id)` are remembered for the rest of the request, so asking twice costs one query. When a plugin shows many posts at once (a widget, a custom listing, a feed), load the whole list up front with `$kernel->categories->primeForPosts($postIds)`, `$kernel->tags->primeForPosts($postIds)`, `$kernel->users->primeFindById($authorIds)`, `$kernel->media->primeFind($mediaIds)` and `$kernel->thumbnails->primeForMedia($mediaIds)`. Each is one query for the whole list, after which the per-post lookups read from memory instead of costing a query per post. Core's own listings, search results and feeds already do this. Changes made through the same services during the request clear what they remember.

**In-app notifications.** A plugin can put a message in a signed-in user's admin Notifications inbox (the screen with the unread count in the sidebar) through [`NotificationService`](../app/Services/NotificationService.php): `(new NotificationService($kernel->database, $tablePrefix))->notify($userId, 'my_plugin_event', 'Plain-text message', $url)`. `$type` is a free-form string of up to 50 characters, the message is plain text (escaped on display, capped at 500 characters), and `$url` is where clicking the notification takes the user (an absolute `http(s)` URL or a site-relative path; anything else is ignored). An optional fifth argument, `$badge`, is a role slug (`'editor'`) shown as a small role badge beside the message, for notices about something a staff member wrote; `notifyUsersWithCapability()` takes it as its last argument. Read notifications older than 90 days are pruned automatically. Register each type with `register_notification_type()` (see Notifications above) so it gets a label, an action button, and a mute option; pick your own prefix for a plugin's types.

## Also see

- [`THEME-DEVELOPMENT.md`](THEME-DEVELOPMENT.md) — template-tag API, template hierarchy, widget/menu/Theme-Options registration.
- [`THIRD-PARTY.md`](THIRD-PARTY.md) — every third-party JS asset bundled or referenced, and the CSP implications of adding another one.
- The README's [Architecture](../README.md) section — the core service classes and what each one is responsible for.
