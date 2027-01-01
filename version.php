<?php

/**
 * The application version number, read by the admin System Information page and the update pipeline.
 *
 * @package LumoraPress
 * @subpackage Core
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

return [
    'version' => '1.8.0',
    // Read from a new package by the installed updater, so older sites refuse it before changing any files.
    'requires_php' => '8.3.0',
];
