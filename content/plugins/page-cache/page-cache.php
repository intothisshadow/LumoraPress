<?php

/**
 * The Page Cache plugin's main file: plugin metadata header and bootstrap.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.7.0
 */

declare(strict_types=1);

/*
 * Plugin Name: Page Cache
 * Plugin URI: https://lumorapress.org/plugins/page-cache
 * Description: Stores pages shown to visitors as files and serves them before the database is touched, for hosts without LiteSpeed. Cached pages keep loading while MySQL is down or out of connections.
 * Version: 0.1.0
 * Author: Lumora Press
 * Author URI: https://lumorapress.org
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Tags: performance, cache, speed
 * Requires at least: 1.7.0
 * Requires PHP: 8.2
 */

namespace LumoraPress\Plugins\PageCache;

use LumoraPress\Core\ActiveConfig;

require_once __DIR__ . '/src/PageStore.php';
require_once __DIR__ . '/src/PageCacheDriver.php';
require_once __DIR__ . '/src/EarlyServer.php';

$pageCacheDirectory = LUMORA_ROOT . '/storage/cache';
$pageCacheDropIn = $pageCacheDirectory . '/early-serve.php';
$pageCacheStore = new PageStore(
    $pageCacheDirectory . '/pages',
    max(1, (int) ActiveConfig::instance()->option('page_cache_max_mb', '256')) * 1_048_576,
);

/*
 * The file index.php runs before bootstrap. It is written on every load that finds it missing
 * rather than only on activation, because the plugin isn't loaded yet at the moment it is
 * switched on.
 */
if (!is_file($pageCacheDropIn) && (is_dir($pageCacheDirectory) || mkdir($pageCacheDirectory, 0755, true))) {
    file_put_contents($pageCacheDropIn, <<<'PHP'
<?php

declare(strict_types=1);

$pageCacheServer = dirname(__DIR__, 2) . '/content/plugins/page-cache/src/EarlyServer.php';

if (is_file($pageCacheServer)) {
    require_once $pageCacheServer;
    \LumoraPress\Plugins\PageCache\EarlyServer::serve(dirname(__DIR__, 2));
}
PHP);
}

add_filter('cache_drivers', static function (array $drivers) use ($pageCacheStore): array {
    $drivers['page-cache'] = new PageCacheDriver($pageCacheStore);

    return $drivers;
});

add_action('cache_response_ready', static function (string $body, array $tags, int $lifetime) use ($pageCacheStore): void {
    $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
    $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
    $path = (string) parse_url($uri, PHP_URL_PATH);

    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || ($_SERVER['QUERY_STRING'] ?? '') !== '' || $host === '' || $path === '') {
        return;
    }

    // A visitor with these cookies is served live pages, so their view must never become everyone's copy.
    foreach (EarlyServer::BYPASS_COOKIES as $cookie) {
        if (isset($_COOKIE[$cookie])) {
            return;
        }
    }

    $https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    $pageCacheStore->store(PageStore::key($host, $path, $https), $path, $body, $tags, $lifetime, headers_list());
});

// Switching the plugin off must not leave stored pages that nothing purges any more.
add_action('plugin_deactivated', static function (string $slug) use ($pageCacheStore, $pageCacheDropIn): void {
    if ($slug !== 'page-cache') {
        return;
    }

    $pageCacheStore->purgeAll();

    if (is_file($pageCacheDropIn)) {
        unlink($pageCacheDropIn);
    }
});

add_filter('cache_diagnostics', static function (array $rows) use ($pageCacheStore): array {
    $stats = $pageCacheStore->stats();
    $rows['Stored pages'] = $stats['pages'];
    $rows['Stored size'] = number_format($stats['bytes'] / 1_048_576, 1) . ' MB';

    return $rows;
});
