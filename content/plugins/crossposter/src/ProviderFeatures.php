<?php

/**
 * What a service can do, so shared screens don't assume every service behaves alike.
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

final class ProviderFeatures
{
    /**
     * @param array<string, string> $modes Send modes the service offers, value => label; the first is the default.
     * @param ?int $characterLimit Services with a limit only receive a short post.
     */
    public function __construct(
        public readonly array $modes,
        public readonly bool $fullContent = true,
        public readonly bool $update = true,
        public readonly ?int $characterLimit = null,
        public readonly bool $tags = false,
    ) {
    }
}
