<?php

/**
 * Removes the Downloads plugin's data when it is deleted with data removal chosen.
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
    'erases' => 'All download entries, download categories, GitHub links, the saved GitHub account and access token, and temporary export files. Media Library files and redirects are kept.',
    'backup' => 'To keep a copy, cancel, activate Downloads and use Downloads › Export / Import. A database backup also holds the entries, but not the downloadable files.',
    'run' => static function (UninstallContext $context): void {
        $context->emptyTables(
            'download_github_images',
            'download_github_sources',
            'downloads',
            'download_categories',
        );
        $context->deleteOptions(
            'downloads_github_account',
            'downloads_github_repos_cache',
            'downloads_github_token',
            'downloads_github_check_results',
        );
        $context->removeStorage('downloads-transfer');
    },
];
