<?php

/**
 * Validates database table prefixes, which are concatenated into SQL and so can never be bound as parameters.
 *
 * @package LumoraPress
 * @subpackage Database
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.4.1
 */

declare(strict_types=1);

namespace LumoraPress\Core\Database;

use InvalidArgumentException;

final class TablePrefix
{
    // The same characters WordPress and Lumora Gallery accept, so any real prefix
    // from either still validates. \z, not $, which would also accept a trailing newline.
    private const PATTERN = '/^[A-Za-z0-9_]+\z/';

    public static function isValid(string $prefix): bool
    {
        return preg_match(self::PATTERN, $prefix) === 1;
    }

    /**
     * Returns $prefix unchanged, or throws if it could alter the SQL it is placed in.
     *
     * @throws InvalidArgumentException
     * @psalm-taint-escape sql
     */
    public static function assertValid(string $prefix): string
    {
        if (!self::isValid($prefix)) {
            throw new InvalidArgumentException('Table prefix may only contain letters, numbers, and underscores.');
        }

        return $prefix;
    }
}
