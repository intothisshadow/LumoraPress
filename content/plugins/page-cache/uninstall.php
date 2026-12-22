<?php

/**
 * Removes the Page Cache plugin's stored pages and its early-serve file when it is deleted with data removal chosen.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.1.0
 */

declare(strict_types=1);

use LumoraPress\Core\Plugin\UninstallContext;

return [
    'erases' => 'Every stored page and the file that serves them early.',
    'backup' => null,
    'run' => static function (UninstallContext $context): void {
        $context->removeStorage('cache/pages');
        $context->removeStorage('cache/early-serve.php');
        $context->deleteOptions('page_cache_max_mb');
    },
];
