<?php

/**
 * The Crossposter plugin's main file: plugin metadata header and hook registration.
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

/*
 * Plugin Name: Crossposter
 * Plugin URI: https://lumorapress.org/plugins/crossposter
 * Description: Send a published post to Tumblr when you choose to, from the post editor. Nothing is ever sent automatically.
 * Version: 0.1.0
 * Author: Lumora Press
 * Author URI: https://lumorapress.org
 * License: GPL-3.0-or-later
 * License URI: https://www.gnu.org/licenses/gpl-3.0.html
 * Tags: tumblr, crosspost, sharing
 * Requires at least: 1.6.0
 * Requires PHP: 8.2
 */

namespace LumoraPress\Plugins\Crossposter;

use LumoraPress\Core\Kernel;
use LumoraPress\Models\Post;
use LumoraPress\Models\User;

require_once __DIR__ . '/src/CrosspostException.php';
require_once __DIR__ . '/src/ProviderFeatures.php';
require_once __DIR__ . '/src/ProviderField.php';
require_once __DIR__ . '/src/CrosspostContent.php';
require_once __DIR__ . '/src/TagSelection.php';
require_once __DIR__ . '/src/CrosspostResult.php';
require_once __DIR__ . '/src/CrosspostProvider.php';
require_once __DIR__ . '/src/CredentialStore.php';
require_once __DIR__ . '/src/CrosspostRecords.php';
require_once __DIR__ . '/src/ContentBuilder.php';
require_once __DIR__ . '/src/CrosspostService.php';
require_once __DIR__ . '/src/HttpClient.php';
require_once __DIR__ . '/src/TumblrContentConverter.php';
require_once __DIR__ . '/src/TumblrProvider.php';
require_once __DIR__ . '/src/EditorActions.php';

// Every service, bundled or not, joins through this one filter.
add_filter('crossposter_providers', static function (array $providers, Kernel $kernel): array {
    $providers['tumblr'] = new TumblrProvider(
        new CredentialStore($kernel->config, 'tumblr'),
        new HttpClient(),
        site_origin(),
        LUMORA_ROOT . '/storage/logs/crossposter-last-error.json',
    );

    return $providers;
});

add_filter('post_editor_action', static fn (?string $redirect, string $form, array $input, User $user, Kernel $kernel): ?string => $form === EditorActions::FORM
    ? EditorActions::handle($input, $user, $kernel)
    : $redirect);

add_action('post_editor_panels', static function (Post $post, User $user, Kernel $kernel): void {
    EditorActions::render($post, $user, $kernel);
});

add_action('post_editor_forms', static function (Post $post, User $user, Kernel $kernel): void {
    EditorActions::renderForms($post, $user, $kernel);
});

add_filter('plugin_action_links_crossposter', static fn (array $links): array => [
    ...$links,
    ['label' => 'Settings', 'url' => admin_url('settings/crossposter')],
]);
