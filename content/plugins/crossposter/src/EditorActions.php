<?php

/**
 * The post editor's Crossposter panel and the action it submits.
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

namespace LumoraPress\Plugins\Crossposter;

use LumoraPress\Core\Kernel;
use LumoraPress\Core\Security\Csrf;
use LumoraPress\Models\Post;
use LumoraPress\Models\User;

final class EditorActions
{
    public const FORM = 'crosspost_send';

    private const FLASH = 'lp_crosspost_flash';

    public static function service(Kernel $kernel): CrosspostService
    {
        $providers = array_filter(
            (array) apply_filters('crossposter_providers', [], $kernel),
            static fn (mixed $provider): bool => $provider instanceof CrosspostProvider,
        );

        return new CrosspostService(
            $providers,
            new CrosspostRecords($kernel->database, (string) $kernel->config->get('table_prefix', 'lp_')),
        );
    }

    public static function defaultTagsOption(string $service): string
    {
        return 'crosspost_default_tags_' . $service;
    }

    public static function csrfAction(string $service, int $postId): string
    {
        return self::FORM . '_' . $service . '_' . $postId;
    }

    /**
     * @param array<string, mixed> $input
     * @return string Where to send the browser afterwards.
     */
    public static function handle(array $input, User $user, Kernel $kernel): string
    {
        $postId = (int) ($input['id'] ?? 0);
        $service = is_string($input['service'] ?? null) ? $input['service'] : '';
        $post = $kernel->posts->findById($postId);
        $back = admin_url('posts/new') . '?id=' . $postId . '#lp-crosspost';

        if ($post === null || !Csrf::verify(self::csrfAction($service, $postId), is_string($input['csrf_token'] ?? null) ? $input['csrf_token'] : null)) {
            $_SESSION[self::FLASH] = ['error', 'Your session expired. Nothing was sent.'];

            return $back;
        }

        try {
            $result = self::service($kernel)->crosspost(
                $post,
                $user,
                $service,
                is_string($input['crosspost_action'] ?? null) ? $input['crosspost_action'] : CrosspostService::ACTION_SEND,
                is_string($input['crosspost_mode'] ?? null) ? $input['crosspost_mode'] : '',
                ($input['crosspost_content'] ?? 'full') === 'full',
                static fn (): CrosspostContent => ContentBuilder::build($post, $kernel),
                new TagSelection(
                    is_string($input['crosspost_tags'] ?? null) ? $input['crosspost_tags'] : '',
                    isset($input['crosspost_post_tags']),
                    (string) $kernel->config->option(self::defaultTagsOption($service), ''),
                ),
            );
            $_SESSION[self::FLASH] = ['success', trim('Sent. ' . $result->note)];
        } catch (CrosspostException $exception) {
            $_SESSION[self::FLASH] = ['error', $exception->getMessage()];
        }

        return $back;
    }

    public static function render(Post $post, User $user, Kernel $kernel): void
    {
        if (!CrosspostService::mayCrosspost($post, $user) || !$post->isPubliclyVisible()) {
            return;
        }

        $service = self::service($kernel);
        $flash = $_SESSION[self::FLASH] ?? null;
        unset($_SESSION[self::FLASH]);

        require dirname(__DIR__) . '/views/editor-panel.php';
    }

    /**
     * The panel sits inside the editor's own form, where forms can't be nested,
     * so its controls point at these forms by id.
     */
    public static function renderForms(Post $post, User $user, Kernel $kernel): void
    {
        if (!CrosspostService::mayCrosspost($post, $user) || !$post->isPubliclyVisible()) {
            return;
        }

        foreach (self::service($kernel)->providers() as $id => $provider) {
            if ($provider->isConnected()) {
                require dirname(__DIR__) . '/views/editor-form.php';
            }
        }
    }

    public static function formId(string $service): string
    {
        return 'lp-crosspost-form-' . $service;
    }
}
