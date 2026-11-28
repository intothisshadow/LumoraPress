<?php

/**
 * Removes the Emoji Picker plugin's data when it is deleted with data removal chosen.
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
    'erases' => 'Its settings and every user\'s list of recently used emoji.',
    'backup' => null,
    'run' => static function (UninstallContext $context): void {
        $context->deleteOptions('emoji_picker_settings');
        $context->clearUserColumn('recent_emoji');
    },
];
