<?php

/**
 * Removes the Crossposter plugin's data when it is deleted with data removal chosen.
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

use LumoraPress\Core\Plugin\UninstallContext;

return [
    'erases' => 'The saved Tumblr keys and connection, and the record of which posts were sent. Posts already on Tumblr stay there.',
    'backup' => 'To keep the record of sent posts, make a database backup first.',
    'run' => static function (UninstallContext $context): void {
        $context->emptyTables('crosspost_records');
        $context->deleteOptions('crosspost_tumblr', 'crosspost_default_tags_tumblr');
        $context->removeStorage('logs/crossposter-last-error.json');
    },
];
