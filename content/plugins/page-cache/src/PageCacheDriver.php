<?php

/**
 * Stored pages are dropped through the cache driver interface, so every existing purge call reaches them.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.1.0
 */

declare(strict_types=1);

namespace LumoraPress\Plugins\PageCache;

use LumoraPress\Core\Cache\CacheDriverInterface;

final class PageCacheDriver implements CacheDriverInterface
{
    public function __construct(private readonly PageStore $store)
    {
    }

    public function name(): string
    {
        return 'page-cache';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function purgeUrl(string $url): void
    {
        $host = (string) ($_SERVER['HTTP_HOST'] ?? '');
        $path = (string) parse_url($url, PHP_URL_PATH);

        // Without a host there is no way to name the stored copy, and a stale page is worse than an empty cache.
        if ($host === '' || $path === '') {
            $this->store->purgeAll();

            return;
        }

        $this->store->purgeKey(PageStore::key($host, $path, true));
        $this->store->purgeKey(PageStore::key($host, $path, false));
    }

    public function purgeTag(string $tag): void
    {
        $this->store->purgeTag($tag);
    }

    public function purgeAll(): void
    {
        $this->store->purgeAll();
    }
}
