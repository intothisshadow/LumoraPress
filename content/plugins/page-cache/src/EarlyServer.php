<?php

/**
 * Answers a request from a stored page before Lumora Press has loaded.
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

/**
 * Runs from storage/cache/early-serve.php, ahead of bootstrap, so it must stand alone: no
 * autoloader, no configuration and no database. That is the point, since a stored page
 * still loads when MySQL is down or out of connections. Anything it can't answer with
 * confidence returns, and the request carries on through the normal front controller.
 */
final class EarlyServer
{
    /** Cookies that mark a visitor who must see the live page: signed in, or a returning commenter. */
    public const BYPASS_COOKIES = ['lp_logged_in', 'lumora_press_remember', 'lp_commenter_name', 'lp_commenter_email'];

    public static function serve(string $root): void
    {
        $server = $_SERVER;

        if (($server['REQUEST_METHOD'] ?? '') !== 'GET' || ($server['QUERY_STRING'] ?? '') !== '' || self::hasBypassCookie()) {
            return;
        }

        $uri = (string) ($server['REQUEST_URI'] ?? '');
        $path = (string) parse_url($uri, PHP_URL_PATH);
        $host = (string) ($server['HTTP_HOST'] ?? '');

        if ($path === '' || $host === '' || str_contains($path, '/admin')) {
            return;
        }

        $https = !empty($server['HTTPS']) && $server['HTTPS'] !== 'off';
        $key = hash('sha256', ($https ? 's' : 'p') . "\n" . strtolower($host) . "\n" . (rtrim($path, '/') === '' ? '/' : rtrim($path, '/')));
        $file = $root . '/storage/cache/pages/' . substr($key, 0, 2) . '/' . $key . '.cache';
        $handle = @fopen($file, 'rb');

        if ($handle === false) {
            return;
        }

        $meta = json_decode((string) fgets($handle), true);

        if (!is_array($meta) || (int) ($meta['expires'] ?? 0) <= time()) {
            fclose($handle);

            return;
        }

        $headers = is_array($meta['headers'] ?? null) ? $meta['headers'] : [];
        $etag = self::headerValue($headers, 'etag');
        $browserCopy = is_string($server['HTTP_IF_NONE_MATCH'] ?? null) ? $server['HTTP_IF_NONE_MATCH'] : '';

        header('X-Lumora-Page-Cache: hit');
        header('Age: ' . max(0, time() - (int) ($meta['created'] ?? time())));

        if ($etag !== null && $browserCopy !== '' && str_contains($browserCopy, $etag)) {
            // Only the validators: the browser keeps the headers of the copy it holds.
            foreach (['etag', 'cache-control', 'vary'] as $name) {
                $value = self::headerValue($headers, $name);

                if ($value !== null) {
                    header($name . ': ' . $value);
                }
            }

            http_response_code(304);
            fclose($handle);
            exit;
        }

        foreach ($headers as $line) {
            if (is_string($line)) {
                header($line);
            }
        }

        http_response_code(200);
        fpassthru($handle);
        fclose($handle);
        exit;
    }

    private static function hasBypassCookie(): bool
    {
        foreach (self::BYPASS_COOKIES as $name) {
            if (isset($_COOKIE[$name])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $headers
     */
    private static function headerValue(array $headers, string $name): ?string
    {
        foreach ($headers as $line) {
            if (is_string($line) && strtolower(trim((string) strstr($line, ':', true))) === $name) {
                return trim((string) substr((string) strstr($line, ':'), 1));
            }
        }

        return null;
    }
}
