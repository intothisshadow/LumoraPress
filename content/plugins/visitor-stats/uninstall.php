<?php

/**
 * Removes the Visitor Stats plugin's data when it is deleted with data removal chosen.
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
    'erases' => 'All recorded post views and visitor statistics, the imported country data, and its settings.',
    'backup' => 'To keep the statistics, make a database backup first. It doesn’t include the imported country data, which can be imported again.',
    'run' => static function (UninstallContext $context): void {
        $context->emptyTables(
            'post_views',
            'view_stats_referrers',
            'view_stats_browsers',
            'view_stats_devices',
            'view_stats_countries',
        );
        $context->deleteOptions('track_post_views', 'stats_widget_show_views');
        $context->removeStorage('geoip');
    },
];
