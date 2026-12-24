<?php

/**
 * The Visitor & Post View Statistics plugin's main file: plugin metadata header and bootstrap.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.8.0
 */

declare(strict_types=1);

/*
 * Plugin Name: Visitor & Post View Statistics
 * Plugin URI: https://lumorapress.org/plugins/visitor-stats
 * Description: A local, privacy-respecting page-view counter for the Dashboard, with optional country/referrer/browser/device breakdowns — no third-party analytics service, no cookies/sessions, and no raw IP address, User-Agent string, or full referrer URL ever persisted. Off by default until configured in Settings.
 * Version: 0.4.0
 * Author: Lumora Press
 * Author URI: https://lumorapress.org
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Tags: statistics, dashboard, privacy
 * Requires at least: 1.7.0
 * Requires PHP: 8.2
 */

namespace LumoraPress\Plugins\VisitorStats;

use LumoraPress\Core\ActiveConfig;
use LumoraPress\Core\ActiveKernel;
use LumoraPress\Models\Post;
use LumoraPress\Models\User;

require_once __DIR__ . '/src/PostViewService.php';
require_once __DIR__ . '/src/ViewStatsService.php';
require_once __DIR__ . '/src/UserAgentParser.php';

/*
 * A post page can be served from the page cache without PHP running, so views are counted
 * by a small script on the page that posts to the route below instead of by the page request.
 * single_post_viewed fires whenever the page is rendered, and the script tag it leads to is
 * stored with the cached copy. Tracking is read lazily (via ActiveConfig, not at plugin-load
 * time, when no Kernel exists yet) so activating the plugin never starts collecting data
 * before an admin has turned it on.
 */
$visitorStatsBeaconPostId = null;

add_action('single_post_viewed', static function (Post $post, bool $isGuest) use (&$visitorStatsBeaconPostId): void {
    if ($isGuest && ActiveConfig::instance()->option('track_post_views', '') === '1') {
        $visitorStatsBeaconPostId = $post->id;
    }
});

add_action('footer_assets', static function () use (&$visitorStatsBeaconPostId): void {
    if ($visitorStatsBeaconPostId === null) {
        return;
    }

    echo '<script defer src="' . esc_url(core_asset_url('js/post-view-beacon.js')) . '"'
        . ' data-post-id="' . (int) $visitorStatsBeaconPostId . '"'
        . ' data-endpoint="' . esc_url(site_url('visitor-stats/view')) . '"></script>' . "\n";
});

add_action('register_routes', static function (mixed $router): void {
    $router->post('/visitor-stats/view', static function (): void {
        header('Cache-Control: no-store, private');
        http_response_code(204);

        $kernel = ActiveKernel::instance();

        if ($kernel->auth->check() || $kernel->config->option('track_post_views', '') !== '1') {
            return;
        }

        $userAgent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? '');
        $userAgentParser = new UserAgentParser();

        // Checked before any query so crawler traffic costs no database work.
        if ($userAgentParser->isBot($userAgent)) {
            return;
        }

        $post = $kernel->posts->findById(is_numeric($_POST['post_id'] ?? null) ? (int) $_POST['post_id'] : 0);

        if ($post === null || !$post->isPubliclyVisible()) {
            return;
        }

        $tablePrefix = (string) $kernel->config->get('table_prefix', 'lp_');
        $postViews = new PostViewService($kernel->database, $tablePrefix);
        $viewStats = new ViewStatsService($kernel->database, $tablePrefix, LUMORA_ROOT . '/storage/geoip/ranges.bin');

        $postViews->recordView($post->id);

        $referrerHost = parse_url(is_string($_POST['referrer'] ?? null) ? $_POST['referrer'] : '', PHP_URL_HOST);
        $siteHost = parse_url((string) site_url(), PHP_URL_HOST);
        $viewStats->recordReferrer(
            !is_string($referrerHost) || $referrerHost === '' || $referrerHost === $siteHost ? 'Direct / None' : $referrerHost,
        );

        $viewStats->recordBrowser($userAgentParser->browser($userAgent));
        $viewStats->recordDevice($userAgentParser->deviceType($userAgent));

        $countryCode = $viewStats->countryForIp((string) ($_SERVER['REMOTE_ADDR'] ?? ''));

        if ($countryCode !== null) {
            $viewStats->recordCountry($countryCode);
        }
    });
});

/*
 * Adds a "Views" column to Posts > All Posts. The page's post ids arrive
 * with the columns filter so every row's total comes from one grouped
 * query, held here until the per-row action fires.
 */
$visitorStatsListViews = [];

add_filter('posts_list_columns', static function (array $columns, array $posts, User $currentUser) use (&$visitorStatsListViews): array {
    if (!$currentUser->can('edit_posts') || ActiveConfig::instance()->option('track_post_views', '') !== '1') {
        return $columns;
    }

    $kernel = ActiveKernel::instance();
    $postViews = new PostViewService($kernel->database, (string) $kernel->config->get('table_prefix', 'lp_'));
    $visitorStatsListViews = $postViews->totalsForPosts(array_map(static fn (Post $post): int => $post->id, $posts));

    $columns['views'] = 'Views';

    return $columns;
});

add_action('posts_list_column', static function (string $column, Post $post) use (&$visitorStatsListViews): void {
    if ($column === 'views') {
        echo (int) ($visitorStatsListViews[$post->id] ?? 0);
    }
});

/*
 * Adds an all-time "Views" line to the public Statistics widget, but only
 * when the site owner opts in: publishing a traffic figure is a choice,
 * not something activating a counter should do on its own.
 */
add_filter('statistics_widget_items', static function (array $stats): array {
    $config = ActiveConfig::instance();

    if ($config->option('track_post_views', '') !== '1' || $config->option('stats_widget_show_views', '') !== '1') {
        return $stats;
    }

    $kernel = ActiveKernel::instance();
    $postViews = new PostViewService($kernel->database, (string) $kernel->config->get('table_prefix', 'lp_'));
    $stats['Views'] = $postViews->siteWideTotals()['all_time'];

    return $stats;
});

/*
 * Adds this plugin's own Dashboard panel — a no-op hook
 * (admin/views/dashboard.php) that any plugin could use, not something
 * this plugin owns. Gated on edit_posts, same as other Dashboard panels
 * with an equivalent capability requirement.
 */
add_action('dashboard_widgets', static function (User $currentUser): void {
    if (!$currentUser->can('edit_posts') || ActiveConfig::instance()->option('track_post_views', '') !== '1') {
        return;
    }

    $kernel = ActiveKernel::instance();
    $tablePrefix = (string) $kernel->config->get('table_prefix', 'lp_');
    $postViews = new PostViewService($kernel->database, $tablePrefix);
    $viewStats = new ViewStatsService($kernel->database, $tablePrefix, LUMORA_ROOT . '/storage/geoip/ranges.bin');

    require __DIR__ . '/views/dashboard-widget.php';
});

/*
 * Declares this widget's own stable id so a signed-in admin can drag it
 * into position among the built-in Dashboard widgets, not just always
 * see it pinned last. Mirrors the action above's exact same gate — a
 * widget that won't actually render this request shouldn't reserve a
 * slot in the saved order either.
 */
add_filter('dashboard_widget_ids', static function (array $ids, User $currentUser): array {
    if (!$currentUser->can('edit_posts') || ActiveConfig::instance()->option('track_post_views', '') !== '1') {
        return $ids;
    }

    $ids[] = 'visitor_stats';

    return $ids;
});

// LP-166: one-click access to this plugin's own Settings child — worth
// having even though it already appears in the sidebar, same as WordPress
// plugins with their own menu still commonly show a Settings link.
add_filter('plugin_action_links_visitor-stats', static fn (array $links): array => [
    ...$links,
    ['label' => 'Settings', 'url' => admin_url('visitor-stats/settings')],
]);

/*
 * A stale GeoIP dataset degrades silently (no error, just occasionally
 * wrong countries) since this plugin never checks MaxMind for a newer
 * release itself — see README's "no outbound request" stance. Surfaced
 * as a sidebar alert via the generic admin_sidebar_alerts filter
 * (layout-header.php) rather than a core code change, gated on the same
 * manage_options capability the Settings screen itself requires.
 */
add_filter('admin_sidebar_alerts', static function (array $alerts, User $currentUser): array {
    if (!$currentUser->can('manage_options')) {
        return $alerts;
    }

    $kernel = ActiveKernel::instance();
    $tablePrefix = (string) $kernel->config->get('table_prefix', 'lp_');
    $viewStats = new ViewStatsService($kernel->database, $tablePrefix, LUMORA_ROOT . '/storage/geoip/ranges.bin');

    if (!$viewStats->geoipIsStale()) {
        return $alerts;
    }

    $alerts[] = [
        'variant' => 'warning',
        'url' => admin_url('visitor-stats/settings'),
        'title' => 'The imported GeoLite2 country data is over 6 months old. Consider re-importing a fresh download from Visitor Stats > Settings.',
        'label' => 'GeoIP data is <strong>outdated</strong>',
    ];

    return $alerts;
});
