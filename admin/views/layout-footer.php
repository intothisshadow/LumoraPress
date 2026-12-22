<?php

/**
 * The shared admin page chrome's closing markup, included at the bottom of every admin view.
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

use LumoraPress\Core\Security\Csrf;

if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}
?>
    </main>
</div>
<?php if (isset($currentUser) && $currentUser->can('upload_files')): ?>
    <?php // Config and markup for the image editor dialog that image pickers and the editors open (image-editor.js). ?>
    <div hidden data-lp-image-editor-config data-url="<?= esc_url(admin_url('media/media')) ?>" data-csrf="<?= esc_attr(Csrf::token('edit_image_ajax')) ?>"></div>
    <template id="lp-image-editor-template">
        <?php
        $imageEditorInline = false;
        $imageEditorMedia = null;
        require __DIR__ . '/partials/image-editor.php';
        ?>
    </template>
<?php endif; ?>
<script src="<?= esc_url(admin_asset_url('js/admin-search.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/nav-toggle.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/sidebar-mode.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/flyout-nav.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/sidebar-scroll.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/mobile-nav-toggle.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/dynamic-style.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/admin-tabs.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/tag-input.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/category-quick-add.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/url-preview.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/permalink-preview.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/date-time-format-preview.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/custom-fields.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/contact-form-fields.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/featured-image-crop.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/image-editor.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/multi-upload.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/thumbnail-bulk.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/theme-browser.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/plugin-browser.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/file-meta.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/content-editor.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/comment-editor.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/downloads-picker.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/github-import.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/featured-image-picker.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/maintenance-preview.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/header-images.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/widget-editor.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/theme-file-editor.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/folder-drag-drop.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/folder-tree-toggle.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/media-folder-sidebar.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/media-file-drag-drop.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/media-folder-jump.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/sortable.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/category-tree-toggle.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/quick-edit.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/update-upload.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/update-progress.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/update-continue.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/import-continue.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/sweep-batch.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/github-check.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/native-import-continue.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/geoip-import-continue.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/media-import-continue.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/search-index.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/cache-headers-test.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/select-all.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/bulk-action-confirm.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/confirm-submit.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/auto-submit.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/color-field-reset.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/customize-draft.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/color-picker-field.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/export-format.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/export-continue.js')) ?>" defer></script>
<script src="<?= esc_url(admin_asset_url('js/step-progress.js')) ?>" defer></script>
<?php if (\LumoraPress\Core\Theme\MediaViewer::isUsed()): ?>
    <!-- Media Viewer & Lightbox — see content/themes/lumora-classic/footer.php's identical block for why this is CDN-loaded and conditional. -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/photoswipe@5.4.4/dist/photoswipe.css">
    <?php /* See content/themes/lumora-classic/footer.php's identical block for why this is a data-* attribute rather than an inline <script> — CSP's script-src has no inline allowance. */ ?>
    <script type="module" data-lp-media-viewer data-show-filenames="<?= $kernel->config->option('lightbox_show_filenames', '0') === '1' ? '1' : '0' ?>" src="<?= esc_url(admin_asset_url('js/media-viewer.js')) ?>"></script>
<?php endif; ?>
</body>
</html>
