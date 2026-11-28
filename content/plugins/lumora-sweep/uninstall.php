<?php

/**
 * Removes the Lumora Sweep plugin's data when it is deleted with data removal chosen.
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
    'erases' => 'Its cleanup and reminder settings, and its reminder notifications.',
    'backup' => null,
    'run' => static function (UninstallContext $context): void {
        $context->deleteOptions(
            'sweep_inactive_age_days',
            'sweep_inactive_signin_days',
            'sweep_trashed_users_days',
            'sweep_unused_terms_enabled',
            'sweep_reminder_threshold',
            'sweep_reminder_interval_days',
            'sweep_reminder_checked_at',
            'sweep_reminder_sent_at',
            'sweep_reminder_count',
        );
        $context->deleteNotifications('sweep_reminder');
    },
];
