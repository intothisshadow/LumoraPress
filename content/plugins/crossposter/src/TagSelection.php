<?php

/**
 * The tags one send carries besides, or instead of, the post\'s own.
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

final class TagSelection
{
    private const MAX_STORED = 1000;

    public function __construct(
        /** Comma-separated, as the author typed them for this post. */
        public readonly string $extra = '',
        public readonly bool $includePostTags = true,
        /** Comma-separated, from the settings screen. */
        public readonly string $defaults = '',
    ) {
    }

    /** @return array<int, string> */
    public static function parse(string $tags): array
    {
        return self::unique(explode(',', $tags));
    }

    /** What is remembered for the post: the author's own additions, tidied. */
    public function stored(): string
    {
        return mb_substr(implode(', ', self::parse($this->extra)), 0, self::MAX_STORED);
    }

    /**
     * @param array<int, string> $postTags
     * @return array<int, string>
     */
    public function applyTo(array $postTags): array
    {
        return self::unique(array_merge(
            $this->includePostTags ? $postTags : [],
            self::parse($this->extra),
            self::parse($this->defaults),
        ));
    }

    /**
     * @param array<int, string> $tags
     * @return array<int, string> Without blanks, leading #s or repeats that differ only in case.
     */
    private static function unique(array $tags): array
    {
        $unique = [];

        foreach ($tags as $tag) {
            $tag = trim(ltrim(trim($tag), '#'));

            if ($tag !== '') {
                $unique[mb_strtolower($tag)] ??= $tag;
            }
        }

        return array_values($unique);
    }
}
