<?php

/**
 * Where a sent post ended up on the service.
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

final class CrosspostResult
{
    public function __construct(
        public readonly string $destination,
        public readonly string $remoteId,
        public readonly string $url,
        /** Anything the author should know about how it was sent. */
        public readonly string $note = '',
    ) {
    }
}
