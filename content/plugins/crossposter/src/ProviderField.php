<?php

/**
 * One setting a service needs before it can be connected.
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

final class ProviderField
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly bool $secret = false,
        public readonly string $hint = '',
    ) {
    }
}
