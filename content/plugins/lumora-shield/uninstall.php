<?php

/**
 * Removes the Lumora Shield plugin's data when it is deleted with data removal chosen.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

use LumoraPress\Core\Plugin\UninstallContext;

return [
    'erases' => 'Its settings, blacklists and whitelists, and the spam and blocked-request logs.',
    'backup' => 'To keep the logs and lists, make a database backup first.',
    'run' => static function (UninstallContext $context): void {
        $context->emptyTables('spam_events', 'enumeration_attempts');
        $context->deleteOptions('lumora_shield_settings');
    },
];
