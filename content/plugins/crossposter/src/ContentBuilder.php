<?php

/**
 * Turns a post into the service-independent content that is sent.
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
use LumoraPress\Models\Post;

final class ContentBuilder
{
    public static function build(Post $post, Kernel $kernel): CrosspostContent
    {
        $source = str_replace('<!--more-->', '', $post->content);
        $html = $kernel->content->render($source, $post->contentFormat);

        $featured = $post->featuredImageId !== null ? $kernel->media->find($post->featuredImageId) : null;

        if ($featured !== null) {
            $html = '<img src="' . esc_url($kernel->media->url($featured)) . '" alt="">' . $html;
        }

        return new CrosspostContent(
            $post->title,
            $html,
            html_entity_decode(strip_tags(get_the_excerpt($post)), ENT_QUOTES | ENT_HTML5, 'UTF-8'),
            post_permalink($post),
            (string) $kernel->config->option('site_name', ''),
            array_values(array_map(static fn ($tag): string => $tag->name, $kernel->tags->tagsForPost($post->id))),
        );
    }
}
