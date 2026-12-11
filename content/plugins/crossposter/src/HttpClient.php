<?php

/**
 * A minimal HTTPS client, replaceable in tests.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.6.0
 */

declare(strict_types=1);

namespace LumoraPress\Plugins\Crossposter;

use Closure;
use LumoraPress\Core\Errors\QuietCall;

class HttpClient
{
    private const TIMEOUT_SECONDS = 20;

    /**
     * @param ?Closure(string, string, array<int, string>, ?string): ?array{status: int, body: string} $transport
     */
    public function __construct(private readonly ?Closure $transport = null)
    {
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}|null Null when the service couldn't be reached.
     */
    public function request(string $method, string $url, array $headers = [], ?string $body = null): ?array
    {
        // Tumblr requires the same User-Agent on every request.
        $headers[] = 'User-Agent: LumoraPress-Crossposter';

        return $this->transport !== null
            ? ($this->transport)($method, $url, $headers, $body)
            : $this->send($method, $url, $headers, $body);
    }

    /**
     * @param array<int, string> $headers
     * @return array{status: int, body: string}|null
     */
    private function send(string $method, string $url, array $headers, ?string $body): ?array
    {
        if (function_exists('curl_init')) {
            $handle = curl_init($url);

            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CUSTOMREQUEST => $method,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_TIMEOUT => self::TIMEOUT_SECONDS,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
            ]);

            if ($body !== null) {
                curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
            }

            $response = curl_exec($handle);

            return is_string($response) ? ['status' => (int) curl_getinfo($handle, CURLINFO_HTTP_CODE), 'body' => $response] : null;
        }

        if (!ini_get('allow_url_fopen')) {
            return null;
        }

        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => (string) $body,
                'timeout' => self::TIMEOUT_SECONDS,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);

        $status = 0;
        $response = QuietCall::run(static function () use ($url, $context, &$status): string|false {
            $stream = fopen($url, 'rb', false, $context);

            if ($stream === false) {
                return false;
            }

            $wrapper = stream_get_meta_data($stream)['wrapper_data'] ?? [];

            foreach (is_array($wrapper) ? $wrapper : [] as $line) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $matches) === 1) {
                    $status = (int) $matches[1];
                }
            }

            $contents = stream_get_contents($stream);
            fclose($stream);

            return $contents;
        });

        return is_string($response) ? ['status' => $status, 'body' => $response] : null;
    }
}
