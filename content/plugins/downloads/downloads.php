<?php

/**
 * The Downloads plugin's main file: plugin metadata header.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.6.0
 */

declare(strict_types=1);

/*
 * Plugin Name: Downloads
 * Plugin URI: https://lumorapress.org/plugins/downloads
 * Description: A dedicated admin screen to manage downloadable files and links — add a new download (an uploaded file or an external URL), give it a title, description, and category, and see every download grouped by category in one place. Show them anywhere with the [lumora_downloads] shortcode, or list the newest ones a page at a time with [lumora_recent_downloads].
 * Version: 0.6.1
 * Author: Lumora Press
 * Author URI: https://lumorapress.org
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Tags: downloads, files, media
 * Requires at least: 0.6.0
 * Requires PHP: 8.2
 */

namespace LumoraPress\Plugins\Downloads;

use LumoraPress\Core\ActiveKernel;
use LumoraPress\Core\Kernel;
use LumoraPress\Core\Shortcodes\ShortcodeField;
use LumoraPress\Core\Shortcodes\ShortcodeFieldType;

require_once __DIR__ . '/src/DownloadType.php';
require_once __DIR__ . '/src/DownloadStatus.php';
require_once __DIR__ . '/src/Download.php';
require_once __DIR__ . '/src/DownloadCategory.php';
require_once __DIR__ . '/src/DownloadCategoryService.php';
require_once __DIR__ . '/src/DownloadService.php';
require_once __DIR__ . '/src/DownloadMediaUrlMasker.php';
require_once __DIR__ . '/src/ImportedDownloadsFinder.php';
require_once __DIR__ . '/src/DescriptionImageExtractor.php';
require_once __DIR__ . '/src/DownloadCardBuilder.php';
require_once __DIR__ . '/src/DownloadsShortcode.php';
require_once __DIR__ . '/src/GitHubRepositoryRef.php';
require_once __DIR__ . '/src/GitHubImportException.php';
require_once __DIR__ . '/src/GitHubClient.php';
require_once __DIR__ . '/src/ReadmeTransformer.php';
require_once __DIR__ . '/src/GitHubSourceStore.php';
require_once __DIR__ . '/src/GitHubTokenStore.php';
require_once __DIR__ . '/src/GitHubImportService.php';
require_once __DIR__ . '/src/GitHubUpdateScanner.php';
require_once __DIR__ . '/src/DownloadsPortabilityService.php';

// Needs no Kernel services until content actually contains [lumora_downloads]
// (it opens its own database connection then), so it's safe to construct here.
$downloadsShortcode = new DownloadsShortcode();

add_filter('content_html', static fn (string $html): string => $downloadsShortcode->renderShortcodes($html), 20);

// Only a card with more than one image needs the script that adds the previous/next buttons;
// without it the images still scroll and snap.
add_action('footer_assets', static function (): void {
    if (DownloadCardBuilder::scriptUsed()) {
        echo '<script src="' . esc_url(core_asset_url('js/download-card.js')) . '" defer></script>' . "\n";
    }
});

// The import preview shows each screenshot straight from GitHub before anything is copied, so
// that one admin screen needs raw.githubusercontent.com in img-src; no other page is widened.
add_filter('csp_directives', static function (array $directives): array {
    $path = rtrim((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?? ''), '/');

    if (!str_ends_with($path, '/downloads/import-github')) {
        return $directives;
    }

    $directives['img-src'] = ($directives['img-src'] ?? "'self'") . ' https://raw.githubusercontent.com';

    return $directives;
});

// Keeps the GitHub source records in step with what is deleted; best-effort, since a
// cleanup failure must never block deleting the download or the Media item itself.
add_action('download_deleted', static function (int $downloadId): void {
    try {
        $kernel = ActiveKernel::instance();
        (new GitHubSourceStore($kernel->database, (string) $kernel->config->get('table_prefix', 'lp_')))->deleteForDownload($downloadId);
    } catch (\Throwable) {
        // Stale rows are harmless: nothing reads a source for a download that no longer exists.
    }
});

add_action('media_deleted', static function (int $mediaId): void {
    try {
        $kernel = ActiveKernel::instance();
        (new GitHubSourceStore($kernel->database, (string) $kernel->config->get('table_prefix', 'lp_')))->removeImagesForMedia($mediaId);
    } catch (\Throwable) {
        // The next update treats a screenshot with no live Media item as new either way.
    }
});

// Category choices need $kernel->database, unavailable this early, so this
// hooks 'register_shortcodes' rather than calling register_shortcode() directly.
add_action('register_shortcodes', static function (mixed $registry, Kernel $kernel): void {
    $categoryService = new DownloadCategoryService($kernel->database, (string) $kernel->config->get('table_prefix', 'lp_'));
    $categoryChoices = static function () use ($categoryService): array {
        static $choices = null;

        if ($choices === null) {
            $choices = [];

            foreach ($categoryService->listAll() as $category) {
                $choices[(string) $category->id] = $category->name;
            }
        }

        return $choices;
    };

    register_shortcode('lumora_downloads', 'Downloads from Category', [
        new ShortcodeField('category_id', 'Category', ShortcodeFieldType::Select, required: true, choices: $categoryChoices),
        new ShortcodeField('show_size', 'Show file size', ShortcodeFieldType::Checkbox, default: '0'),
    ]);

    register_shortcode('lumora_downloads_all', 'All Downloads from Category', [
        new ShortcodeField('category_id', 'Category', ShortcodeFieldType::Select, required: true, choices: $categoryChoices, help: 'Lists the category\'s downloads together with any files and links filed in a Media folder with the same name, such as downloads imported from WordPress.'),
        new ShortcodeField('show_size', 'Show file size', ShortcodeFieldType::Checkbox, default: '0'),
    ]);

    // Same shortcode as above, offered separately: the picker can't make one entry
    // serve both "a category" and "one download", so this inserts download_id instead.
    register_shortcode('lumora_downloads_single', 'Single Download', [
        new ShortcodeField('download_id', 'Download ID', ShortcodeFieldType::Number, required: true, help: 'The number in the ID column of Downloads › All Downloads, or in its Shortcode column.'),
        new ShortcodeField('show_size', 'Show file size', ShortcodeFieldType::Checkbox, default: '0'),
    ], 'lumora_downloads');

    register_shortcode('lumora_recent_downloads', 'Recent Downloads', [
        new ShortcodeField('category_id', 'Category (optional)', ShortcodeFieldType::Select, choices: static fn (): array => ['' => 'Every category'] + $categoryChoices()),
        new ShortcodeField('per_page', 'Downloads per page', ShortcodeFieldType::Number, default: '10'),
        new ShortcodeField('show_size', 'Show file size', ShortcodeFieldType::Checkbox, default: '0'),
    ]);
});

// LP-166: one-click access to this plugin's own top-level menu — worth
// having even though it already appears in the sidebar, same as WordPress
// plugins with their own menu still commonly show a Settings link.
add_filter('plugin_action_links_downloads', static fn (array $links): array => [
    ...$links,
    ['label' => 'Settings', 'url' => admin_url('downloads')],
]);
