<?php

/**
 * A failed crosspost step, with a message that is safe to show the user.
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

use RuntimeException;

final class CrosspostException extends RuntimeException
{
    /**
     * $detail is for the log only: it may quote the service's response.
     */
    public function __construct(string $message, public readonly string $detail = '', public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
