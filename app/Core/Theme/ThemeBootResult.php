<?php

/**
 * Which theme ended up loaded for this request, and why it differs if it does.
 *
 * @package LumoraPress
 * @subpackage Themes
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Theme;

final class ThemeBootResult
{
    /**
     * @param array<int, string> $missingFiles Files the configured theme lacks.
     */
    public function __construct(
        public readonly string $activeSlug,
        public readonly string $configuredSlug,
        public readonly array $missingFiles = [],
        public readonly ?string $pendingSlug = null,
    ) {
    }
}
