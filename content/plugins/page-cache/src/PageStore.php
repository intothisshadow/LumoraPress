<?php

/**
 * Stores cached page responses as files and removes them again.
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

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * One file per page: a JSON line describing it, then the body, so a hit needs a single read.
 * A tag index lists the files carrying each tag, which keeps a purge from opening every page.
 * EarlyServer reads the same layout without any of Lumora Press loaded, so the file name
 * and format here are the contract between the two.
 */
final class PageStore
{
    private const DEFAULT_MAX_BYTES = 268_435_456;

    private const MAX_BODY_BYTES = 5_242_880;

    private const TRIM_ONE_STORE_IN = 50;

    /** Response headers that belong to one delivery, not to the page. */
    private const SKIPPED_HEADERS = ['set-cookie', 'content-length', 'transfer-encoding', 'connection', 'keep-alive', 'date', 'server', 'x-powered-by'];

    public function __construct(
        private readonly string $directory,
        private readonly int $maxBytes = self::DEFAULT_MAX_BYTES,
    ) {
    }

    public static function key(string $host, string $path, bool $https): string
    {
        $trimmed = rtrim($path, '/');

        return hash('sha256', ($https ? 's' : 'p') . "\n" . strtolower($host) . "\n" . ($trimmed === '' ? '/' : $trimmed));
    }

    /**
     * @param array<int, string> $tags
     * @param array<int, string> $headers raw "Name: value" lines, as headers_list() returns them
     */
    public function store(string $key, string $path, string $body, array $tags, int $lifetime, array $headers): void
    {
        if ($lifetime <= 0 || $body === '' || strlen($body) > self::MAX_BODY_BYTES || preg_match('/^[0-9a-f]{64}$/', $key) !== 1) {
            return;
        }

        $now = time();
        $meta = json_encode([
            'path' => $path,
            'created' => $now,
            'expires' => $now + $lifetime,
            'tags' => array_values($tags),
            'headers' => $this->storableHeaders($headers),
        ], JSON_THROW_ON_ERROR);

        $file = $this->fileFor($key);

        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0755, true) && !is_dir(dirname($file))) {
            return;
        }

        // Written beside the target and renamed in, so a reader never sees half a page.
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';

        if (file_put_contents($temporary, $meta . "\n" . $body, LOCK_EX) === false) {
            return;
        }

        rename($temporary, $file);

        foreach ($tags as $tag) {
            $this->addToTagIndex($tag, $key);
        }

        if (random_int(1, self::TRIM_ONE_STORE_IN) === 1) {
            $this->trim();
        }
    }

    public function purgeKey(string $key): void
    {
        if (preg_match('/^[0-9a-f]{64}$/', $key) === 1) {
            @unlink($this->fileFor($key));
        }
    }

    public function purgeTag(string $tag): void
    {
        $index = $this->tagIndexFor($tag);

        if ($index === null || !is_file($index)) {
            return;
        }

        foreach (file($index, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $key) {
            $this->purgeKey($key);
        }

        @unlink($index);
    }

    public function purgeAll(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
    }

    /**
     * Drops expired pages, then the oldest ones until the folder is back under 80% of its limit.
     */
    public function trim(): void
    {
        if (!is_dir($this->directory)) {
            return;
        }

        $files = [];
        $total = 0;
        $now = time();

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS)) as $item) {
            if ($item->getExtension() !== 'cache') {
                continue;
            }

            $size = (int) $item->getSize();
            $modified = (int) $item->getMTime();
            $files[$item->getPathname()] = [$modified, $size];
            $total += $size;
        }

        foreach ($files as $path => [, $size]) {
            if ($this->isExpired($path, $now)) {
                @unlink($path);
                $total -= $size;
                unset($files[$path]);
            }
        }

        if ($total <= $this->maxBytes) {
            return;
        }

        asort($files);

        foreach ($files as $path => [, $size]) {
            if ($total <= (int) ($this->maxBytes * 0.8)) {
                break;
            }

            @unlink($path);
            $total -= $size;
        }
    }

    /**
     * @return array{pages: int, bytes: int}
     */
    public function stats(): array
    {
        $pages = 0;
        $bytes = 0;

        if (is_dir($this->directory)) {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS)) as $item) {
                if ($item->getExtension() === 'cache') {
                    $pages++;
                    $bytes += (int) $item->getSize();
                }
            }
        }

        return ['pages' => $pages, 'bytes' => $bytes];
    }

    public function fileFor(string $key): string
    {
        return $this->directory . '/' . substr($key, 0, 2) . '/' . $key . '.cache';
    }

    private function isExpired(string $path, int $now): bool
    {
        $handle = @fopen($path, 'rb');

        if ($handle === false) {
            return false;
        }

        $meta = json_decode((string) fgets($handle), true);
        fclose($handle);

        return !is_array($meta) || (int) ($meta['expires'] ?? 0) <= $now;
    }

    /**
     * @param array<int, string> $headers
     * @return array<int, string>
     */
    private function storableHeaders(array $headers): array
    {
        $kept = [];

        foreach ($headers as $line) {
            $name = strtolower(trim((string) strstr($line, ':', true)));

            if ($name !== '' && !in_array($name, self::SKIPPED_HEADERS, true)) {
                $kept[] = $line;
            }
        }

        return $kept;
    }

    private function addToTagIndex(string $tag, string $key): void
    {
        $index = $this->tagIndexFor($tag);

        if ($index === null) {
            return;
        }

        if (!is_dir(dirname($index))) {
            @mkdir(dirname($index), 0755, true);
        }

        file_put_contents($index, $key . "\n", FILE_APPEND | LOCK_EX);
    }

    private function tagIndexFor(string $tag): ?string
    {
        // A tag can come from a plugin, so it never reaches the filesystem unfiltered.
        $safe = preg_replace('/[^a-z0-9_-]/', '', strtolower($tag));

        return $safe === '' || $safe === null ? null : $this->directory . '/tags/' . $safe . '.idx';
    }
}
