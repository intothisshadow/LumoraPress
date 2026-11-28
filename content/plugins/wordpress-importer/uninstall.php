<?php

/**
 * Removes the WordPress Importer plugin's data when it is deleted with data removal chosen.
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
    'erases' => 'Its temporary working files. Imported content stays as normal site content.',
    'backup' => null,
    'run' => static function (UninstallContext $context): void {
        $context->removeStorage('wordpress-importer');
    },
];
