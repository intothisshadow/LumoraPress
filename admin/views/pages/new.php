<?php

/**
 * The admin page editor (both new-page and edit-page).
 *
 * @package LumoraPress
 * @subpackage Admin
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */
/** @var \LumoraPress\Core\Kernel $kernel */
/** @var \LumoraPress\Models\User $currentUser */

use LumoraPress\Controllers\Admin\PagesController;
use LumoraPress\Core\Content\TextDiff;
use LumoraPress\Core\Security\Csrf;
use LumoraPress\Core\Security\TrustedImageOrigins;
use LumoraPress\Models\ContentFormat;
use LumoraPress\Models\Page;
use LumoraPress\Models\PageStatus;
use LumoraPress\Models\PageVisibility;
use LumoraPress\Models\RevisionableType;
use LumoraPress\Plugins\FontAwesome\FontAwesomeService;

if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}

/**
 * Shared shape for one Media row in the "Insert Image" picker. This page
 * has no controller of its own, so this stays inline here.
 *
 * @param array<string, mixed> $item
 * @param array<int, array<string, mixed>> $thumbnailsForItem
 * @return array<string, mixed>
 */
$buildEditorPickerItem = static function (array $item, array $thumbnailsForItem) use ($kernel): array {
    $sizes = [
        'full' => [
            'url' => $kernel->media->url($item),
            'width' => (int) ($item['width'] ?? 0),
            'height' => (int) ($item['height'] ?? 0),
        ],
    ];

    foreach ($thumbnailsForItem as $thumbnail) {
        $sizes[(string) $thumbnail['size_name']] = [
            'url' => $kernel->thumbnails->url($item, (string) $thumbnail['size_name']),
            'width' => (int) $thumbnail['width'],
            'height' => (int) $thumbnail['height'],
        ];
    }

    return [
        'id' => (int) $item['id'],
        'url' => $kernel->media->url($item),
        'name' => (string) $item['file_name'],
        'alt' => (string) ($item['alt_text'] ?? ''),
        'caption' => (string) ($item['caption'] ?? ''),
        'folderId' => $item['folder_id'] !== null ? (int) $item['folder_id'] : null,
        'sizes' => $sizes,
    ] + $kernel->media->pickerMeta($item);
};

// Editor image upload and format-switch conversion, as JSON sub-actions
// rather than their own admin page/route.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'editor_upload') {
    // Discard the output buffer before sending a JSON response.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    if (!$currentUser->can('upload_files') || !Csrf::verify('editor_upload', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['error' => 'Not permitted.']);
        exit;
    }

    if (!isset($_FILES['file']) || $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        http_response_code(422);
        echo json_encode(['error' => 'Upload failed.', 'csrfToken' => Csrf::token('editor_upload')]);
        exit;
    }

    try {
        $uploaded = $kernel->media->upload($_FILES['file'], $currentUser->id);
        // Without this, an image uploaded from the editor's "Upload New"
        // step would report no size options in $buildEditorPickerItem().
        $kernel->thumbnails->generate($uploaded);

        echo json_encode([
            'data' => ['filePath' => $kernel->media->url($uploaded)],
            'url' => $kernel->media->url($uploaded),
            // Lets a freshly uploaded image drop straight into the
            // picker's Attachment Display Settings step.
            'item' => $buildEditorPickerItem($uploaded, $kernel->thumbnails->thumbnailsFor((int) $uploaded['id'])),
            'csrfToken' => Csrf::token('editor_upload'),
        ]);
    } catch (\Throwable $exception) {
        http_response_code(422);
        echo json_encode(['error' => $exception->getMessage(), 'csrfToken' => Csrf::token('editor_upload')]);
    }

    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'media_picker_query') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    if (!$currentUser->can('edit_posts') || !Csrf::verify('media_picker_query', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['error' => 'Not permitted.']);
        exit;
    }

    $term = trim((string) ($_POST['term'] ?? ''));
    $folderId = (int) ($_POST['folder_id'] ?? 0);
    $page = max(1, (int) ($_POST['page'] ?? 1));
    $perPage = 40;

    $filters = ['type' => 'image'];

    if ($term !== '') {
        $filters['term'] = $term;
    }

    if ($folderId > 0) {
        $filters['folderIds'] = [$folderId];
    }

    $result = $kernel->media->query($filters, $perPage, ($page - 1) * $perPage);
    // One batched query for every item's thumbnails rather than one per item.
    $thumbnailsByMediaId = $kernel->thumbnails->thumbnailsForMany(
        array_map(static fn (array $item): int => (int) $item['id'], $result['items']),
    );

    echo json_encode([
        'items' => array_map(
            static fn (array $item): array => $buildEditorPickerItem($item, $thumbnailsByMediaId[(int) $item['id']] ?? []),
            $result['items'],
        ),
        'total' => $result['total'],
        // Csrf::verify() is single-use, so each response must hand back
        // a fresh token for the picker's next query within the dialog.
        'csrfToken' => Csrf::token('media_picker_query'),
    ]);
    exit;
}

// Featured Image sidebar box's own grid picker — a separate sub-action
// from media_picker_query above since both pickers can be open at once
// and Csrf::token() overwrites the single stored token per action name.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'featured_image_picker_query') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    if (!$currentUser->can('edit_posts') || !Csrf::verify('featured_image_picker_query', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['error' => 'Not permitted.']);
        exit;
    }

    $term = trim((string) ($_POST['term'] ?? ''));
    $folderId = (int) ($_POST['folder_id'] ?? 0);
    $page = max(1, (int) ($_POST['page'] ?? 1));
    $perPage = 40;

    $filters = ['type' => 'image'];

    if ($term !== '') {
        $filters['term'] = $term;
    }

    if ($folderId > 0) {
        $filters['folderIds'] = [$folderId];
    }

    $result = $kernel->media->query($filters, $perPage, ($page - 1) * $perPage);
    $thumbnailsByMediaId = $kernel->thumbnails->thumbnailsForMany(
        array_map(static fn (array $item): int => (int) $item['id'], $result['items']),
    );

    echo json_encode([
        'items' => array_map(
            static fn (array $item): array => $buildEditorPickerItem($item, $thumbnailsByMediaId[(int) $item['id']] ?? []),
            $result['items'],
        ),
        'total' => $result['total'],
        'csrfToken' => Csrf::token('featured_image_picker_query'),
    ]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'editor_autosave') {
    // Server-side copy of the editor's unsaved draft (existing pages only),
    // offered back as "Load autosave" if the browser or session is lost.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    $autosaveTarget = $kernel->pages->findById((int) ($_POST['id'] ?? 0));
    $autosaveAllowed = $autosaveTarget !== null
        && ($currentUser->can('edit_others_posts') || $autosaveTarget->authorId === $currentUser->id);

    if (!$autosaveAllowed || !Csrf::verify('editor_autosave', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['error' => 'Not permitted.']);
        exit;
    }

    $kernel->revisions->saveAutosave(
        RevisionableType::Page,
        $autosaveTarget->id,
        mb_substr(trim((string) ($_POST['title'] ?? '')), 0, 191),
        (string) ($_POST['content'] ?? ''),
        $autosaveTarget->excerpt,
        ContentFormat::tryFrom((string) ($_POST['content_format'] ?? '')) ?? $autosaveTarget->contentFormat,
        $currentUser->id,
    );

    echo json_encode(['savedAt' => date('H:i'), 'csrfToken' => Csrf::token('editor_autosave')]);
    exit;
}

// "Insert/Edit Link" dialog's "Or link to existing content" search —
// spans both PostService and PageService rather than a single controller.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'link_picker_query') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    if (!$currentUser->can('edit_posts') || !Csrf::verify('link_picker_query', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['error' => 'Not permitted.']);
        exit;
    }

    $term = trim((string) ($_POST['term'] ?? ''));
    $linkPickerFilters = $term !== '' ? ['term' => $term] : [];

    $linkPickerItems = [];

    foreach ($kernel->posts->paginateForAdmin(1, 25, null, $linkPickerFilters + ['titleOnly' => true])['posts'] as $resultPost) {
        $linkPickerDate = $resultPost->publishedAt ?? $resultPost->updatedAt;
        $linkPickerItems[] = [
            'title' => $resultPost->title,
            'url' => post_permalink($resultPost),
            'type' => 'Post',
            'date' => $linkPickerDate->format('Y/m/d'),
            'sortKey' => $linkPickerDate->format('Y-m-d H:i:s'),
        ];
    }

    foreach ($kernel->pages->paginateForAdmin(1, 25, null, $linkPickerFilters)['pages'] as $resultPage) {
        $linkPickerDate = $resultPage->publishedAt ?? $resultPage->updatedAt;
        $linkPickerItems[] = [
            'title' => $resultPage->title,
            'url' => page_permalink($resultPage),
            'type' => 'Page',
            'date' => $linkPickerDate->format('Y/m/d'),
            'sortKey' => $linkPickerDate->format('Y-m-d H:i:s'),
        ];
    }

    usort($linkPickerItems, static fn (array $a, array $b): int => $b['sortKey'] <=> $a['sortKey']);

    echo json_encode([
        'items' => array_map(
            static fn (array $item): array => ['title' => $item['title'], 'url' => $item['url'], 'type' => $item['type'], 'date' => $item['date']],
            array_slice($linkPickerItems, 0, 40),
        ),
        'csrfToken' => Csrf::token('link_picker_query'),
    ]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'font_awesome_icon_query') {
    // FontAwesomeService's class must be guarded rather than assumed
    // loaded — this page is reachable regardless of which plugins are active.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    $csrfToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null;

    if (class_exists(FontAwesomeService::class, false)) {
        FontAwesomeService::instance()->queryIconsForPicker($_POST, $csrfToken);
    } else {
        http_response_code(404);
        echo json_encode(['error' => 'Font Awesome is not active.']);
    }

    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'emoji_picker_record_recent') {
    // Core UserService work, not delegated to the optional Emoji Picker
    // plugin's own service.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    if (!Csrf::verify('emoji_picker_record_recent', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['error' => 'Not permitted.']);
        exit;
    }

    $insertedEmoji = trim((string) ($_POST['emoji'] ?? ''));

    if ($insertedEmoji === '') {
        http_response_code(400);
        echo json_encode(['error' => 'Missing emoji.']);
        exit;
    }

    $recent = $kernel->users->addRecentEmoji($currentUser->id, $insertedEmoji, lp_emoji_picker_data()['recentLimit']);
    do_action('lp_emoji_inserted', $insertedEmoji, $currentUser->id);

    echo json_encode(['recent' => $recent, 'csrfToken' => Csrf::token('emoji_picker_record_recent')]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['form'] ?? null) === 'convert_content') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    header('Content-Type: application/json');

    if (!Csrf::verify('convert_content', is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null)) {
        http_response_code(403);
        echo json_encode(['error' => 'Your session expired. Reload the page and try again.']);
        exit;
    }

    $from = ContentFormat::tryFrom((string) ($_POST['from'] ?? ''));
    $to = ContentFormat::tryFrom((string) ($_POST['to'] ?? ''));

    if ($from === null || $to === null) {
        http_response_code(422);
        echo json_encode(['error' => 'Unknown format.']);
        exit;
    }

    // Tokens are single-use, so hand back a fresh one for the next switch.
    echo json_encode([
        'content' => $kernel->content->convertFormat((string) ($_POST['content'] ?? ''), $from, $to),
        'csrf_token' => Csrf::token('convert_content'),
    ]);
    exit;
}

require __DIR__ . '/../partials/editor-layout-save.php';

$pageService = $kernel->pages;
$canPublish = $currentUser->can('publish_posts');
$canDeletePages = $currentUser->can('delete_posts');
$canEditOthersPages = $currentUser->can('edit_others_posts');

$error = null;

/**
 * An author/contributor may only touch their own pages unless they hold
 * edit_others_posts (Administrator/Editor) — Pages reuse the Posts
 * capabilities, since no dedicated page capabilities exist yet.
 */
$canEditPage = static fn (Page $page): bool => $canEditOthersPages || $page->authorId === $currentUser->id;

$controller = new PagesController($kernel->pages, $kernel->revisions, $kernel->media, $kernel->thumbnails);

// POST handling for 'save'/'restore_revision' lives in PagesController;
// this view dispatches to it and turns the result into a redirect or
// $error string. The JSON sub-actions are dispatched separately above.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $form = is_string($_POST['form'] ?? null) ? $_POST['form'] : '';
    $csrfToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null;

    if ($form === 'save' || $form === 'restore_revision') {
        $result = $form === 'save'
            ? $controller->save($_POST, $_FILES, $currentUser->id, $canPublish, $canEditOthersPages, $csrfToken)
            : $controller->restoreRevision($_POST, $currentUser->id, $canEditOthersPages, $csrfToken);

        if ($result->redirectUrl !== null) {
            // Trusted staff shouldn't have to add a domain in Settings
            // just to embed an image. Gated on edit_others_posts, never
            // the plain "can save" check, and never for restore_revision.
            // Scans the *rendered* HTML, not raw $content, since a
            // Markdown page stores `![alt](url)`, not a literal <img> tag.
            if ($form === 'save' && $canEditOthersPages) {
                $savedContentFormat = ContentFormat::tryFrom((string) ($_POST['content_format'] ?? '')) ?? get_active_editor($currentUser->id);
                $renderedForAutoTrust = $kernel->content->render((string) ($_POST['content'] ?? ''), $savedContentFormat);
                TrustedImageOrigins::autoTrustFromContent($kernel->config, $renderedForAutoTrust, site_origin());
            }

            redirect($result->redirectUrl);
        }

        $error = $result->errorMessage;
    }
}

$editingId = isset($_GET['id']) ? (int) $_GET['id'] : null;
$editingPage = null;

if ($editingId !== null) {
    $editingPage = $pageService->findById($editingId);

    if ($editingPage === null || !$canEditPage($editingPage)) {
        header('Location: ' . admin_url('pages/all-pages') . '?error=forbidden');
        exit;
    }
}

// A server-side autosave only matters if it is newer than the saved copy
// and actually differs from it.
$autosave = null;

if ($editingPage !== null) {
    $foundAutosave = $kernel->revisions->findAutosave(RevisionableType::Page, $editingPage->id, $currentUser->id);

    if (
        $foundAutosave !== null
        && $foundAutosave->createdAt > $editingPage->updatedAt
        && $foundAutosave->contentFormat === $editingPage->contentFormat
        && ($foundAutosave->content !== $editingPage->content || $foundAutosave->title !== $editingPage->title)
    ) {
        $autosave = $foundAutosave;
    }
}

$useAutosave = $autosave !== null && isset($_GET['autosave']);
?>
<h1 class="lp-admin__title"><?= $editingPage !== null ? 'Edit Page' : 'Add New Page' ?></h1>

<?php if ($autosave !== null && !$useAutosave): ?>
    <div class="lp-alert lp-alert--info">
        An autosaved draft from <?= esc_html($autosave->createdAt->format('Y/m/d \a\t H:i')) ?> is newer than the saved version.
        <a href="<?= esc_url(admin_url('pages/new') . '?id=' . $editingPage->id . '&autosave=1') ?>">Load autosave</a>
    </div>
<?php endif; ?>

<?php if ($useAutosave): ?>
    <div class="lp-alert lp-alert--info">Autosaved draft loaded. It isn't saved to the page until you save.</div>
<?php endif; ?>


<?php if ($error !== null): ?>
    <div class="lp-alert lp-alert--error"><?= esc_html($error) ?></div>
<?php endif; ?>

<?php if (isset($_GET['saved'])): ?>
    <div class="lp-alert lp-alert--success">Page saved.</div>
<?php endif; ?>

<?php if (isset($_GET['restored'])): ?>
    <div class="lp-alert lp-alert--success">Revision restored.</div>
<?php endif; ?>

<?php if (isset($_GET['duplicated'])): ?>
    <div class="lp-alert lp-alert--success">Page duplicated as a new draft.</div>
<?php endif; ?>

<?php
$page = $editingPage;
$statusOptions = [PageStatus::Draft, PageStatus::PendingReview, PageStatus::Published, PageStatus::Scheduled];
$parentOptions = $pageService->listAllForParentPicker($page?->id);
$currentFeaturedImage = $page?->featuredImageId !== null ? $kernel->media->find($page->featuredImageId) : null;
// The "Insert Image" picker's grid is queried on demand rather than
// preloaded; only the (small) Folder tree is preloaded, for its filter.
$editorFolderTree = array_map(
    static fn (array $row): array => ['id' => $row['folder']->id, 'name' => $row['folder']->name, 'depth' => $row['depth']],
    $kernel->folders->listAllForTree(),
);
// Insert Audio/Insert Video preload the whole list, same as the Folder
// tree above — an audio/video library is typically far smaller than an
// image library, so a paginated grid query isn't needed.
$editorAudioMedia = array_map(
    static fn (array $item): array => ['id' => (int) $item['id'], 'name' => (string) $item['file_name']] + $kernel->media->pickerMeta($item),
    $kernel->media->query(['type' => 'audio'], 500)['items'],
);
$editorVideoMedia = array_map(
    static fn (array $item): array => ['id' => (int) $item['id'], 'name' => (string) $item['file_name']] + $kernel->media->pickerMeta($item),
    $kernel->media->query(['type' => 'video'], 500)['items'],
);
// Documents and archives for "Insert File", inserted as plain links.
$editorFileMedia = array_map(
    static fn (array $item): array => ['id' => (int) $item['id'], 'name' => (string) $item['file_name'], 'url' => $kernel->media->url($item)] + $kernel->media->pickerMeta($item),
    array_merge(
        $kernel->media->query(['type' => 'document'], 250)['items'],
        $kernel->media->query(['type' => 'archive'], 250)['items'],
    ),
);
?>
<?php
$screenType = 'page';
$boxTitles = [
    'publish' => 'Publish',
    'featured_image' => 'Featured Image',
    'comments' => 'Discussion',
    'seo' => 'SEO (optional)',
    'parent' => 'Parent Page',
];
$collapsibleBoxes = ['seo'];
$availableBoxes = ['publish', 'featured_image', 'comments', 'seo', 'parent'];

$savedLayout = $kernel->users->getEditorLayoutPreferences($currentUser->id, $screenType);
$savedOrder = array_values(array_intersect($savedLayout['order'], $availableBoxes));
// Saved order first, then any box not already in it appended at the end
// (covers a first-ever visit, and a future box id added after a user's
// preferences were last saved).
$boxOrder = array_values(array_unique(array_merge($savedOrder, $availableBoxes)));
$collapsedBoxes = array_values(array_intersect($savedLayout['collapsed'], $collapsibleBoxes));

// updateEditorLayoutPreferences() always writes order and collapsed
// together, so an empty $savedLayout['order'] reliably means this user
// has never customized the sidebar. SEO defaults to collapsed on that
// first visit, matching classic WordPress's own postbox defaults.
if ($savedLayout['order'] === []) {
    $collapsedBoxes = array_values(array_intersect(['seo'], $collapsibleBoxes));
}
?>
<section class="lp-admin__panel">
    <form method="post" action="<?= esc_url(admin_url('pages/new')) ?>" enctype="multipart/form-data">
        <?= Csrf::field('page_save') ?>
        <input type="hidden" name="form" value="save">
        <?php if ($page !== null): ?>
            <input type="hidden" name="id" value="<?= (int) $page->id ?>">
        <?php endif; ?>

        <div class="lp-editor-layout">
            <div class="lp-editor-layout__main">
                <p class="lp-field">
                    <label for="page-title">Title</label>
                    <input type="text" id="page-title" name="title" value="<?= esc_attr($useAutosave ? $autosave->title : ($page->title ?? '')) ?>" required>
                </p>

                <?php if ($page !== null && $page->status === PageStatus::Published): ?>
                    <p class="lp-field lp-permalink">
                        <span class="lp-permalink__label">Permalink:</span>
                        <a class="lp-permalink__url" href="<?= esc_url(page_permalink($page)) ?>" target="_blank" rel="noopener"><?= esc_html(page_permalink($page)) ?></a>
                        <a class="lp-button lp-button--secondary lp-permalink__view" href="<?= esc_url(page_permalink($page)) ?>" target="_blank" rel="noopener">View Page</a>
                    </p>
                <?php endif; ?>

                <p class="lp-field">
                    <label for="page-slug">Slug</label>
                    <input type="text" id="page-slug" name="slug" value="<?= esc_attr($page->slug ?? '') ?>">
                    <span class="lp-field__hint">Leave blank to generate one automatically from the title.</span>
                </p>

                <?php $activeContentFormat = $page->contentFormat ?? get_active_editor($currentUser->id); ?>
                <p class="lp-field">
                    <label for="page-content-format">Editor</label>
                    <select id="page-content-format" name="content_format" data-lp-content-format-select>
                        <?php foreach (ContentFormat::cases() as $formatOption): ?>
                            <option value="<?= esc_attr($formatOption->value) ?>" <?= $activeContentFormat === $formatOption ? 'selected' : '' ?>>
                                <?= esc_html($formatOption->label()) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </p>

                <div
                    class="lp-field lp-content-editor lp-content-editor--tall"
                    data-lp-content-editor
                    data-format="<?= esc_attr($activeContentFormat->value) ?>"
                    data-upload-url="<?= esc_url(admin_url('pages/new')) ?>"
                    data-upload-csrf="<?= esc_attr(Csrf::token('editor_upload')) ?>"
                    data-convert-csrf="<?= esc_attr(Csrf::token('convert_content')) ?>"
                    data-media-picker-csrf="<?= esc_attr(Csrf::token('media_picker_query')) ?>"
                    data-link-picker-csrf="<?= esc_attr(Csrf::token('link_picker_query')) ?>"
                    data-shortcodes="<?= esc_attr((string) json_encode($kernel->shortcodes->toArray())) ?>"
                    data-media-folders="<?= esc_attr((string) json_encode($editorFolderTree)) ?>"
                    data-media-audio="<?= esc_attr((string) json_encode($editorAudioMedia)) ?>"
                    data-media-video="<?= esc_attr((string) json_encode($editorVideoMedia)) ?>"
                    data-media-files="<?= esc_attr((string) json_encode($editorFileMedia)) ?>"
                    <?php if (lp_fontawesome_enabled()): ?>
                        data-icon-picker-csrf="<?= esc_attr(Csrf::token('font_awesome_icon_query')) ?>"
                        data-icon-picker-css="<?= esc_attr((string) json_encode((array) apply_filters('lp_fontawesome_css_urls', []))) ?>"
                    <?php endif; ?>
                    <?php if (lp_emoji_picker_enabled()): ?>
                        data-emoji-wysiwyg-enabled="<?= lp_emoji_picker_editor_enabled('wysiwyg') ? '1' : '0' ?>"
                        data-emoji-markdown-enabled="<?= lp_emoji_picker_editor_enabled('markdown') ? '1' : '0' ?>"
                        data-emoji-dataset="<?= esc_attr((string) json_encode(lp_emoji_picker_data()['dataset'])) ?>"
                        data-emoji-default-category="<?= esc_attr(lp_emoji_picker_data()['defaultCategory']) ?>"
                        data-emoji-recent="<?= esc_attr((string) json_encode($kernel->users->getRecentEmoji($currentUser->id))) ?>"
                        data-emoji-record-csrf="<?= esc_attr(Csrf::token('emoji_picker_record_recent')) ?>"
                    <?php endif; ?>
                    data-theme-stylesheet="<?= esc_url(theme_url('style.css')) ?>"
                    data-more-tag-stylesheet="<?= esc_url(admin_asset_url('css/content-editor-iframe.css')) ?>"
                    data-autosave-id="<?= $page !== null ? esc_attr('page-' . $page->id) : '' ?>"
                    data-editor-config="<?= esc_attr(lp_markdown_editor_config()) ?>"
                    data-wysiwyg-config="<?= esc_attr(lp_wysiwyg_editor_config()) ?>"
                    <?php if ($page !== null): ?>
                        data-autosave-csrf="<?= esc_attr(Csrf::token('editor_autosave')) ?>"
                    <?php endif; ?>
                >
                    <label for="page-content">Content</label>
                    <textarea id="page-content" name="content" rows="12"><?= esc_html($useAutosave ? $autosave->content : ($page->content ?? '')) ?></textarea>
                </div>

                <p class="lp-field">
                    <label for="page-excerpt">Excerpt</label>
                    <textarea id="page-excerpt" name="excerpt" rows="3"><?= esc_html($page->excerpt ?? '') ?></textarea>
                </p>
            </div>

            <aside
                class="lp-editor-layout__sidebar"
                data-lp-sortable-group="editor-sidebar"
                data-lp-sortable-ajax-url="<?= esc_url(admin_url('pages/new')) ?>"
                data-lp-sortable-ajax-csrf="<?= esc_attr(Csrf::token('editor_layout_' . $screenType)) ?>"
                data-lp-editor-screen-type="<?= esc_attr($screenType) ?>"
            >
                <?php foreach ($boxOrder as $boxId): ?>
                    <?php
                    $isCollapsed = in_array($boxId, $collapsedBoxes, true);
                    $isCollapsible = in_array($boxId, $collapsibleBoxes, true);
                    ?>
                    <div class="lp-sidebar-box<?= $isCollapsed ? ' lp-sidebar-box--collapsed' : '' ?>" data-lp-sortable-item data-lp-sortable-id="<?= esc_attr($boxId) ?>">
                        <div class="lp-sidebar-box__header" data-lp-drag-handle>
                            <span class="lp-sidebar-box__title"><?= esc_html($boxTitles[$boxId] ?? $boxId) ?></span>
                            <span class="lp-sidebar-box__move">
                                <button type="button" data-lp-sortable-move="up" aria-label="Move &ldquo;<?= esc_attr($boxTitles[$boxId] ?? $boxId) ?>&rdquo; up">&#9650;</button>
                                <button type="button" data-lp-sortable-move="down" aria-label="Move &ldquo;<?= esc_attr($boxTitles[$boxId] ?? $boxId) ?>&rdquo; down">&#9660;</button>
                            </span>
                            <?php if ($isCollapsible): ?>
                                <button type="button" class="lp-sidebar-box__toggle" data-lp-sidebar-box-toggle aria-expanded="<?= $isCollapsed ? 'false' : 'true' ?>" aria-label="Toggle <?= esc_attr($boxTitles[$boxId] ?? $boxId) ?>">
                                    <span aria-hidden="true">&#9662;</span>
                                </button>
                            <?php endif; ?>
                        </div>
                        <div class="lp-sidebar-box__content">
                            <?php switch ($boxId):
                                case 'publish': ?>
                                    <?php if ($canPublish): ?>
                                        <p class="lp-field">
                                            <label for="page-status">Status</label>
                                            <select id="page-status" name="status">
                                                <?php foreach ($statusOptions as $option): ?>
                                                    <option value="<?= esc_attr($option->value) ?>" <?= ($page?->status ?? PageStatus::Draft) === $option ? 'selected' : '' ?>>
                                                        <?= esc_html($option->label()) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </p>

                                        <p class="lp-field">
                                            <label for="page-published-at">Publish date (for scheduled pages)</label>
                                            <input
                                                type="datetime-local"
                                                id="page-published-at"
                                                name="published_at"
                                                value="<?= esc_attr($page?->publishedAt?->format('Y-m-d\TH:i') ?? '') ?>"
                                            >
                                        </p>

                                        <p class="lp-field">
                                            <label for="page-visibility">Visibility</label>
                                            <select id="page-visibility" name="visibility">
                                                <?php foreach (PageVisibility::cases() as $visibilityOption): ?>
                                                    <option value="<?= esc_attr($visibilityOption->value) ?>" <?= ($page?->visibility ?? PageVisibility::Public) === $visibilityOption ? 'selected' : '' ?>>
                                                        <?= esc_html($visibilityOption->label()) ?>
                                                    </option>
                                                <?php endforeach; ?>
                                            </select>
                                        </p>
                                    <?php else: ?>
                                        <p class="lp-field">
                                            <label for="page-status">Status</label>
                                            <select id="page-status" name="status">
                                                <option value="<?= esc_attr(PageStatus::Draft->value) ?>" <?= ($page?->status ?? PageStatus::Draft) !== PageStatus::PendingReview ? 'selected' : '' ?>>Draft</option>
                                                <option value="<?= esc_attr(PageStatus::PendingReview->value) ?>" <?= ($page?->status ?? PageStatus::Draft) === PageStatus::PendingReview ? 'selected' : '' ?>>Submit for Review</option>
                                            </select>
                                            <span class="lp-field__hint">An editor or administrator can publish this page once it's submitted for review.</span>
                                        </p>
                                    <?php endif; ?>

                                    <div class="lp-sidebar-box__actions">
                                        <button type="submit" class="lp-button lp-button--primary">Save Page</button>
                                        <?php if ($page !== null): ?>
                                            <a class="lp-button" href="<?= esc_url(site_url('preview-page/' . $page->id)) ?>" target="_blank" rel="noopener">Preview</a>
                                        <?php endif; ?>
                                        <a class="lp-button" href="<?= esc_url(admin_url('pages/all-pages')) ?>">Cancel</a>
                                    </div>
                                    <?php if ($page !== null && $canDeletePages && $canEditPage($page)): ?>
                                        <?php $trashFormId = 'page-trash-form-' . $page->id; ?>
                                        <div class="lp-sidebar-box__actions lp-sidebar-box__actions--trash">
                                            <input type="hidden" name="csrf_token" value="<?= esc_attr(Csrf::token('page_trash_' . $page->id)) ?>" form="<?= esc_attr($trashFormId) ?>">
                                            <input type="hidden" name="form" value="trash" form="<?= esc_attr($trashFormId) ?>">
                                            <input type="hidden" name="id" value="<?= (int) $page->id ?>" form="<?= esc_attr($trashFormId) ?>">
                                            <button type="submit" class="lp-button lp-button--link lp-button--link--danger" form="<?= esc_attr($trashFormId) ?>" data-lp-confirm="Move this page to the Trash?">Move to Trash</button>
                                        </div>
                                    <?php endif; ?>
                                    <?php break;

                                case 'featured_image':
                                    $record = $page;
                                    $idPrefix = 'page';
                                    require __DIR__ . '/../partials/editor-featured-image.php';
                                    break;

                                case 'comments': ?>
                                    <?php
                                    // The Posts-labeled setting only sets the default for a
                                    // brand-new page; an existing page's saved value always wins.
                                    $defaultCommentsOpen = $page !== null ? $page->commentsOpen : $kernel->commentModeration->defaultCommentsOpenForNewPosts();
                                    ?>
                                    <label class="lp-field--checkbox">
                                        <input type="checkbox" name="comments_open" value="1" <?= $defaultCommentsOpen ? 'checked' : '' ?>>
                                        Allow comments on this page
                                    </label>
                                    <?php break;

                                case 'seo':
                                    $record = $page;
                                    $idPrefix = 'page';
                                    require __DIR__ . '/../partials/editor-seo.php';
                                    break;

                                case 'parent': ?>
                                    <fieldset class="lp-field">
                                        <legend>Parent Page</legend>
                                        <ul class="lp-menus-add-panel__list">
                                            <li>
                                                <label class="lp-field--radio">
                                                    <input type="radio" name="parent_id" value="0" <?= ($page?->parentId ?? 0) === 0 ? 'checked' : '' ?>>
                                                    (No parent)
                                                </label>
                                            </li>
                                            <?php foreach ($parentOptions as $option): ?>
                                                <li<?= $option['depth'] > 0 ? ' data-style-margin-left="' . ((int) $option['depth'] * 1.5) . 'rem"' : '' ?>>
                                                    <label class="lp-field--radio">
                                                        <input type="radio" name="parent_id" value="<?= (int) $option['id'] ?>" <?= ($page?->parentId ?? 0) === $option['id'] ? 'checked' : '' ?>>
                                                        <?= esc_html($option['title']) ?>
                                                    </label>
                                                </li>
                                            <?php endforeach; ?>
                                        </ul>
                                    </fieldset>
                                    <?php break;
                            endswitch; ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </aside>
        </div>
    </form>
</section>

<?php if ($page !== null && $canDeletePages && $canEditPage($page)): ?>
    <form id="page-trash-form-<?= (int) $page->id ?>" method="post" action="<?= esc_url(admin_url('pages/all-pages')) ?>"></form>
<?php endif; ?>

<?php if ($page !== null): ?>
    <?php
    $pageRevisions = $kernel->revisions->listFor(RevisionableType::Page, $page->id);
    $compareRevisionId = isset($_GET['compare_revision']) ? (int) $_GET['compare_revision'] : null;
    $compareRevision = $compareRevisionId !== null ? $kernel->revisions->find($compareRevisionId) : null;

    if ($compareRevision !== null && ($compareRevision->contentType !== RevisionableType::Page || $compareRevision->contentId !== $page->id)) {
        $compareRevision = null;
    }
    ?>
    <section class="lp-admin__panel lp-revisions">
        <h2>Revision History</h2>

        <?php if ($compareRevision !== null): ?>
            <div class="lp-revisions__compare">
                <h3>Comparing revision from <?= esc_html($compareRevision->createdAt->format('M j, Y g:i A')) ?> to the current version</h3>
                <p class="lp-field__hint">Title: “<?= esc_html($compareRevision->title) ?>” → “<?= esc_html($page->title) ?>”</p>
                <pre class="lp-revisions__diff"><?php foreach (TextDiff::compare($compareRevision->content, $page->content) as $diffLine): ?><span class="lp-revisions__diff-line lp-revisions__diff-line--<?= esc_attr($diffLine['type']) ?>"><?= esc_html($diffLine['line']) ?>
</span><?php endforeach; ?></pre>
                <a class="lp-button" href="<?= esc_url(admin_url('pages/new')) ?>?id=<?= (int) $page->id ?>">Close comparison</a>
            </div>
        <?php endif; ?>

        <?php if ($pageRevisions === []): ?>
            <p class="lp-admin__widget-placeholder">No earlier revisions yet — one is saved automatically each time this page is updated.</p>
        <?php else: ?>
            <table class="lp-table">
                <thead>
                    <tr>
                        <th scope="col">Date</th>
                        <th scope="col">Author</th>
                        <th scope="col"><span class="lp-visually-hidden">Actions</span></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($pageRevisions as $pageRevision): ?>
                        <?php $revisionAuthor = $kernel->users->findById($pageRevision->authorId); ?>
                        <tr>
                            <td><?= esc_html($pageRevision->createdAt->format('M j, Y g:i A')) ?></td>
                            <td><?= esc_html($revisionAuthor?->displayName ?? 'Unknown') ?></td>
                            <td class="lp-revisions__actions">
                                <a class="lp-button lp-button--link" href="<?= esc_url(admin_url('pages/new')) ?>?id=<?= (int) $page->id ?>&compare_revision=<?= (int) $pageRevision->id ?>">Compare to current</a>
                                <form method="post" action="<?= esc_url(admin_url('pages/new')) ?>" data-lp-confirm="Restore this revision? The current content will be saved as a new revision first.">
                                    <?= Csrf::field('page_restore_revision_' . $page->id) ?>
                                    <input type="hidden" name="form" value="restore_revision">
                                    <input type="hidden" name="id" value="<?= (int) $page->id ?>">
                                    <input type="hidden" name="revision_id" value="<?= (int) $pageRevision->id ?>">
                                    <button type="submit" class="lp-button lp-button--link">Restore</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endif; ?>
    </section>
<?php endif; ?>
