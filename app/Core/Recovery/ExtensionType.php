<?php

/**
 * The kinds of installable code that can be paused after a fatal error.
 *
 * @package LumoraPress
 * @subpackage Recovery
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Recovery;

enum ExtensionType: string
{
    case Plugin = 'plugin';
    case Theme = 'theme';
}
