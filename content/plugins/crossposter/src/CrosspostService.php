<?php

/**
 * The rules shared by every service: what may be sent, duplicates, records and logging.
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

use LumoraPress\Models\Post;
use LumoraPress\Models\User;

final class CrosspostService
{
    public const ACTION_SEND = 'send';
    public const ACTION_UPDATE = 'update';
    public const ACTION_AGAIN = 'again';

    /**
     * @param array<string, CrosspostProvider> $providers
     */
    public function __construct(
        private readonly array $providers,
        private readonly CrosspostRecords $records,
    ) {
    }

    /** @return array<string, CrosspostProvider> */
    public function providers(): array
    {
        return $this->providers;
    }

    public static function mayCrosspost(Post $post, User $user): bool
    {
        return $user->can('publish_posts')
            && ($post->authorId === $user->id || $user->can('edit_others_posts'));
    }

    /**
     * @param callable(): CrosspostContent $content Built only once every check has passed.
     * @throws CrosspostException
     */
    public function crosspost(Post $post, User $user, string $service, string $action, string $mode, bool $fullContent, callable $content, TagSelection $tags = new TagSelection()): CrosspostResult
    {
        $provider = $this->providers[$service] ?? null;

        if (!self::mayCrosspost($post, $user)) {
            throw new CrosspostException('You are not allowed to crosspost this post.');
        }

        if (!$post->isPubliclyVisible()) {
            throw new CrosspostException('Only a published, publicly visible post can be crossposted.');
        }

        if ($provider === null || !$provider->isConnected()) {
            throw new CrosspostException('That service is not connected.');
        }

        $features = $provider->features();

        if (!isset($features->modes[$mode])) {
            $mode = (string) array_key_first($features->modes);
        }

        $fullContent = $fullContent && $features->fullContent;
        $previous = $this->records->latestFor($post->id, $service);

        if ($previous !== null && $action === self::ACTION_SEND) {
            throw new CrosspostException('This post was already sent. Choose to update that copy or to post it again.');
        }

        if ($action === self::ACTION_UPDATE && ($previous === null || !$features->update)) {
            throw new CrosspostException('There is no copy that can be updated.');
        }

        if (!$features->tags) {
            $tags = new TagSelection();
        }

        $tagged = static function () use ($content, $tags): CrosspostContent {
            $built = $content();

            return $built->withTags($tags->applyTo($built->tags));
        };

        try {
            if ($action === self::ACTION_UPDATE) {
                $result = $provider->update($previous['destination'], $previous['remote_id'], $tagged(), $mode, $fullContent);
                $this->records->markUpdated($previous['id'], $result, $mode, $tags);

                return $result;
            }

            $result = $provider->send($tagged(), $mode, $fullContent);
            $this->records->add($post->id, $service, $result, $mode, $tags);

            return $result;
        } catch (CrosspostException $exception) {
            error_log(sprintf('[crosspost] %s, post %d: %s %s', $service, $post->id, $exception->getMessage(), $exception->detail));

            throw $exception;
        }
    }

    /** @return array{id: int, destination: string, remote_id: string, remote_url: string, mode: string, extra_tags: string, include_post_tags: bool, sent_at: string}|null */
    public function previous(int $postId, string $service): ?array
    {
        return $this->records->latestFor($postId, $service);
    }
}
