<?php

/**
 * Removes the Link Directory plugin's data when it is deleted with data removal chosen.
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
    'erases' => 'All links and link categories. Images in the Media Library are kept.',
    'backup' => 'To keep a copy, cancel, activate Link Directory and use Link Directory › Export / Import.',
    'run' => static function (UninstallContext $context): void {
        $context->emptyTables('link_directory_links', 'link_directory_categories');
    },
];
