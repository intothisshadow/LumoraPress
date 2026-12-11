<?php

/**
 * The post editor's Crossposter panel.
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

use LumoraPress\Plugins\Crossposter\CrosspostService;
use LumoraPress\Plugins\Crossposter\EditorActions;

/** @var \LumoraPress\Models\Post $post */
/** @var CrosspostService $service */
/** @var array{0: string, 1: string}|null $flash */

$connected = array_filter($service->providers(), static fn ($provider): bool => $provider->isConnected());
?>
<section class="lp-admin__panel" id="lp-crosspost">
    <h2>Crossposter</h2>

    <?php if (is_array($flash)): ?>
        <div class="lp-alert lp-alert--<?= esc_attr($flash[0]) ?>"><?= esc_html($flash[1]) ?></div>
    <?php endif; ?>

    <?php if ($connected === []): ?>
        <p class="lp-field__hint">No service is connected. An administrator can connect one under <a href="<?= esc_url(admin_url('settings/crossposter')) ?>">Settings &rsaquo; Crossposter</a>.</p>
    <?php else: ?>
        <p class="lp-field__hint">Sends the last saved version of this post. Save your changes first.</p>
    <?php endif; ?>

    <?php foreach ($connected as $id => $provider): ?>
        <?php
        $features = $provider->features();
        $previous = $service->previous($post->id, $id);
        ?>
        <?php $formId = EditorActions::formId($id); ?>
        <div>
            <h3><?= esc_html($provider->label()) ?></h3>
            <?php // The first button of a form is the one Enter presses, and a disabled one stops Enter sending anything. ?>
            <button type="submit" form="<?= esc_attr($formId) ?>" disabled hidden></button>

            <?php if ($previous !== null): ?>
                <p>
                    <?= esc_html(['draft' => 'Saved as a draft', 'queue' => 'Added to the queue'][$previous['mode']] ?? 'Sent') ?>
                    on <?= esc_html(date('M j, Y g:i A', (int) strtotime($previous['sent_at']))) ?>:
                    <a href="<?= esc_url($previous['remote_url']) ?>" target="_blank" rel="noopener">view on <?= esc_html($provider->label()) ?></a>
                </p>
            <?php endif; ?>

            <p class="lp-field">
                <label for="crosspost-mode-<?= esc_attr($id) ?>">When</label>
                <select id="crosspost-mode-<?= esc_attr($id) ?>" name="crosspost_mode" form="<?= esc_attr($formId) ?>">
                    <?php foreach ($features->modes as $value => $label): ?>
                        <option value="<?= esc_attr($value) ?>" <?= ($previous['mode'] ?? '') === $value ? 'selected' : '' ?>><?= esc_html($label) ?></option>
                    <?php endforeach; ?>
                </select>
            </p>

            <?php if ($features->fullContent): ?>
                <p class="lp-field">
                    <label for="crosspost-content-<?= esc_attr($id) ?>">Content</label>
                    <select id="crosspost-content-<?= esc_attr($id) ?>" name="crosspost_content" form="<?= esc_attr($formId) ?>">
                        <option value="full">Full post, with a link back</option>
                        <option value="excerpt">Excerpt, with a link back</option>
                    </select>
                </p>
            <?php endif; ?>

            <?php if ($features->tags): ?>
                <p class="lp-field">
                    <label for="crosspost-tags-<?= esc_attr($id) ?>">Extra tags</label>
                    <input type="text" id="crosspost-tags-<?= esc_attr($id) ?>" name="crosspost_tags" form="<?= esc_attr($formId) ?>" value="<?= esc_attr($previous['extra_tags'] ?? '') ?>">
                    <span class="lp-field__hint">Separated by commas. Sent to <?= esc_html($provider->label()) ?> only, not added to your post.</span>
                </p>
                <p class="lp-field">
                    <label class="lp-field--checkbox">
                        <input type="checkbox" name="crosspost_post_tags" value="1" form="<?= esc_attr($formId) ?>" <?= ($previous['include_post_tags'] ?? true) ? 'checked' : '' ?>>
                        Also send the post&rsquo;s own tags
                    </label>
                </p>
            <?php endif; ?>

            <?php if ($previous === null): ?>
                <button type="submit" class="lp-button lp-button--primary" name="crosspost_action" form="<?= esc_attr($formId) ?>" value="<?= esc_attr(CrosspostService::ACTION_SEND) ?>">Crosspost to <?= esc_html($provider->label()) ?></button>
            <?php else: ?>
                <?php if ($features->update): ?>
                    <button type="submit" class="lp-button lp-button--primary" name="crosspost_action" form="<?= esc_attr($formId) ?>" value="<?= esc_attr(CrosspostService::ACTION_UPDATE) ?>">Update the <?= esc_html($provider->label()) ?> post</button>
                <?php endif; ?>
                <button type="submit" class="lp-button lp-button--secondary" name="crosspost_action" form="<?= esc_attr($formId) ?>" value="<?= esc_attr(CrosspostService::ACTION_AGAIN) ?>" data-lp-confirm="This post was already sent. Post it a second time?">Post again</button>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
</section>
