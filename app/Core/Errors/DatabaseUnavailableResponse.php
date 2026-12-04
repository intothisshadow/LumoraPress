<?php

/**
 * Builds the answer sent when the database can't be reached: a 503 that asks the caller to retry.
 *
 * @package LumoraPress
 * @subpackage Errors
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.4.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Errors;

/**
 * The failure is temporary and may come from a full connection limit, so the response must
 * never be cached or indexed, and says nothing about the database itself.
 */
final class DatabaseUnavailableResponse
{
    public const STATUS = 503;

    private const RETRY_AFTER_SECONDS = 60;

    private const MESSAGE = 'The site is busy or temporarily unavailable. Please try again shortly.';

    /**
     * @param array<string, mixed> $server the $_SERVER array
     * @return array{headers: array<int, string>, body: string}
     */
    public static function for(array $server): array
    {
        $json = self::wantsJson($server);

        return [
            'headers' => [
                'Content-Type: ' . ($json ? 'application/json' : 'text/html; charset=utf-8'),
                'Retry-After: ' . self::RETRY_AFTER_SECONDS,
                'Cache-Control: no-store',
                'X-Robots-Tag: noindex',
            ],
            'body' => $json ? (string) json_encode(['success' => false, 'error' => self::MESSAGE]) : self::page(),
        ];
    }

    /**
     * Background requests expect JSON. Not every script sets a header of its own, but
     * browsers mark every fetch()/XHR request with an "empty" destination.
     *
     * @param array<string, mixed> $server
     */
    private static function wantsJson(array $server): bool
    {
        return ($server['HTTP_X_REQUESTED_WITH'] ?? '') !== ''
            || ($server['HTTP_SEC_FETCH_DEST'] ?? '') === 'empty'
            || str_contains((string) ($server['HTTP_ACCEPT'] ?? ''), 'application/json');
    }

    private static function page(): string
    {
        $message = self::MESSAGE;

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <meta name="viewport" content="width=device-width, initial-scale=1">
                <title>Temporarily unavailable</title>
            </head>
            <body>
                <h1>Temporarily unavailable</h1>
                <p>{$message}</p>
            </body>
            </html>
            HTML;
    }
}
