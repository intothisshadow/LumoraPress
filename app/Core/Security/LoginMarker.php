<?php

/**
 * A cookie that tells code running before the database is reachable whether a visitor is signed in.
 *
 * @package LumoraPress
 * @subpackage Security
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.7.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Security;

/**
 * The session lives in the database, so a page cache answering a request before bootstrap
 * can't read it. This flag cookie lets it step aside for signed-in visitors. It grants
 * nothing: the session is still what authenticates, so forging the cookie only costs
 * the forger the cached copy.
 */
final class LoginMarker
{
    public const COOKIE = 'lp_logged_in';

    public static function set(): void
    {
        self::send('1', 0);
    }

    public static function clear(): void
    {
        self::send('', time() - 42000);
    }

    private static function send(string $value, int $expires): void
    {
        if (headers_sent()) {
            return;
        }

        setcookie(self::COOKIE, $value, [
            'expires' => $expires,
            'path' => '/',
            'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
