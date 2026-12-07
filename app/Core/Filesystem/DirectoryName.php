<?php

/**
 * Checks that a plugin or theme slug names exactly one directory, so it cannot point outside the folder it is joined to.
 *
 * @package LumoraPress
 * @subpackage Core
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.4.1
 */

declare(strict_types=1);

namespace LumoraPress\Core\Filesystem;

use InvalidArgumentException;

final class DirectoryName
{
    /**
     * Deliberately no stricter than that: plugins and themes can be uploaded by hand
     * under any folder name, and those must keep working.
     */
    public static function isValid(string $name): bool
    {
        // A leading dot covers "." and "..", and hidden folders such as .git are never extensions.
        return $name !== '' && $name[0] !== '.' && strpbrk($name, "/\\\0") === false;
    }

    /**
     * @throws InvalidArgumentException
     * @psalm-taint-escape include
     * @psalm-taint-escape file
     */
    public static function assertValid(string $name): string
    {
        if (!self::isValid($name)) {
            throw new InvalidArgumentException('Not a single directory name.');
        }

        return $name;
    }
}
