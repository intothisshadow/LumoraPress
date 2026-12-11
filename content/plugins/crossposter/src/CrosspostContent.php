<?php

/**
 * A post prepared for sending, independent of any service.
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

final class CrosspostContent
{
    /**
     * @param array<int, string> $tags
     * @param string $html Rendered body with the featured image, if any, first.
     */
    public function __construct(
        public readonly string $title,
        public readonly string $html,
        public readonly string $excerpt,
        public readonly string $url,
        public readonly string $siteName,
        public readonly array $tags = [],
    ) {
    }

    /** @param array<int, string> $tags */
    public function withTags(array $tags): self
    {
        return new self($this->title, $this->html, $this->excerpt, $this->url, $this->siteName, $tags);
    }

    /**
     * Title, excerpt and link trimmed to $limit characters. The link is never cut.
     */
    public function shortText(int $limit): string
    {
        $text = trim($this->title . "\n\n" . $this->excerpt);
        $room = $limit - mb_strlen($this->url) - 2;

        if ($room < 1) {
            return $this->url;
        }

        if (mb_strlen($text) > $room) {
            $text = rtrim(mb_substr($text, 0, $room - 1)) . '…';
        }

        return $text . "\n\n" . $this->url;
    }
}
