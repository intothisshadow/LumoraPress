<?php

/**
 * Detects a missing or ignored root .htaccess so the installer can warn before the first admin login fails.
 *
 * @package LumoraPress
 * @subpackage Core
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Core;

use Throwable;

/**
 * The front page still loads without the rewrite rules because DirectoryIndex
 * serves index.php, so a skipped dotfile upload goes unnoticed until the first
 * admin login. The probe requests /admin/login, which exists only through the
 * catch-all rewrite: a 4xx/5xx from the web server means rewrites don't run.
 * A request that can't be made at all is "unknown", never a warning, so a
 * host that blocks requests to itself doesn't show a false alarm.
 */
final class RewriteCheck
{
    public const PROBE_WORKING = 'working';

    public const PROBE_FAILED = 'failed';

    public const PROBE_UNKNOWN = 'unknown';

    private const PROBE_PATH = 'admin/login';

    /** Kept short so a host that can't reach itself never stalls the success screen. */
    private const PROBE_TIMEOUT = 3;

    /** @var \Closure(string): ?int */
    private readonly \Closure $fetchStatus;

    /**
     * @param null|\Closure(string): ?int $fetchStatus Returns the HTTP status for a URL, or null
     *     when no response was received. Injectable so tests need no network.
     */
    public function __construct(
        private readonly string $root,
        ?\Closure $fetchStatus = null,
    ) {
        $this->fetchStatus = $fetchStatus ?? $this->defaultFetchStatus(...);
    }

    public function htaccessExists(): bool
    {
        return is_file($this->root . '/.htaccess');
    }

    /**
     * Built from the site address (not the host's own idea of its URL) so a
     * subdirectory install is probed under its own base path.
     */
    public static function probeUrl(string $siteUrl): string
    {
        return rtrim($siteUrl, '/') . '/' . self::PROBE_PATH;
    }

    /**
     * @return 'working'|'failed'|'unknown' One of the PROBE_* constants.
     */
    public function probe(string $siteUrl): string
    {
        try {
            $status = ($this->fetchStatus)(self::probeUrl($siteUrl));
        } catch (Throwable) {
            return self::PROBE_UNKNOWN;
        }

        if ($status === null || $status < 100) {
            return self::PROBE_UNKNOWN;
        }

        return $status >= 400 ? self::PROBE_FAILED : self::PROBE_WORKING;
    }

    /**
     * @return array<int, string> Plain-language warnings; empty when nothing looks wrong.
     */
    public function warnings(string $siteUrl): array
    {
        if (!$this->htaccessExists()) {
            return [
                'The <code>.htaccess</code> file is missing from your Lumora Press folder. '
                . 'Without it the front page works, but the admin area and most other pages will not. '
                . 'Files whose names start with a dot are often hidden by file managers and FTP clients, '
                . 'so it is easy to skip them when uploading or extracting. '
                . 'Upload <code>.htaccess</code> from the Lumora Press download to the same folder as <code>index.php</code>.',
            ];
        }

        if ($this->probe($siteUrl) === self::PROBE_FAILED) {
            return [
                'The <code>.htaccess</code> file is present, but your web server does not seem to be using it: '
                . 'a test request to the admin area was answered with an error by the server itself. '
                . 'Your host may need <code>mod_rewrite</code> enabled and <code>AllowOverride All</code> for this folder, '
                . 'or it may not be Apache or LiteSpeed. If the admin login page opens for you, you can ignore this notice.',
            ];
        }

        return [];
    }

    private function defaultFetchStatus(string $url): ?int
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => self::PROBE_TIMEOUT,
                'ignore_errors' => true,
                'follow_location' => 0,
            ],
        ]);

        // Network failures are expected here and map to "unknown", so the warning is suppressed
        // through the error handler rather than an @ operator.
        set_error_handler(static fn (): bool => true);

        // file_get_contents() only assigns this when the request reaches a response.
        $http_response_header = [];

        try {
            $body = file_get_contents($url, false, $context, 0, 1);
            // $http_response_header is deprecated from PHP 8.5; prefer its replacement where it exists.
            $headers = function_exists('http_get_last_response_headers')
                ? (http_get_last_response_headers() ?? [])
                : $http_response_header;
        } finally {
            restore_error_handler();
        }

        if ($body === false && $headers === []) {
            return null;
        }

        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        return $status ?? null;
    }
}
