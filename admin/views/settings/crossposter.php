<?php

/**
 * The admin Settings > Crossposter screen, provided by the bundled Crossposter plugin.
 *
 * @package LumoraPress
 * @subpackage Admin
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.6.0
 */
/** @var \LumoraPress\Core\Kernel $kernel */
/** @var \LumoraPress\Models\User $currentUser */

declare(strict_types=1);

use LumoraPress\Core\Security\Csrf;
use LumoraPress\Plugins\Crossposter\CrosspostException;
use LumoraPress\Plugins\Crossposter\EditorActions;
use LumoraPress\Plugins\Crossposter\TagSelection;

if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}

$providers = EditorActions::service($kernel)->providers();
$settingsUrl = admin_url('settings/crossposter');
$redirectUri = site_origin() . $settingsUrl;
$error = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    $serviceId = is_string($_POST['service'] ?? null) ? $_POST['service'] : '';
    $form = is_string($_POST['form'] ?? null) ? $_POST['form'] : '';
    $provider = $providers[$serviceId] ?? null;
    $token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : null;

    if ($provider !== null && Csrf::verify($form . '_' . $serviceId, $token)) {
        try {
            if ($form === 'crosspost_settings') {
                $provider->saveSettings(array_filter((array) ($_POST['fields'] ?? []), 'is_string'));
            } elseif ($form === 'crosspost_destination') {
                $provider->chooseDestination((string) ($_POST['destination'] ?? ''));
            } elseif ($form === 'crosspost_default_tags' && is_string($_POST['default_tags'] ?? null)) {
                $kernel->config->setOption(EditorActions::defaultTagsOption($serviceId), implode(', ', TagSelection::parse($_POST['default_tags'])));
            } elseif ($form === 'crosspost_disconnect') {
                $provider->disconnect();
            }

            header('Location: ' . $settingsUrl . '?saved=1');
            exit;
        } catch (CrosspostException $exception) {
            $error = $exception->getMessage();
        }
    } else {
        $error = 'Your session expired. Please try again.';
    }
}

// The service sends the browser back here after the owner allows or refuses access.
if (isset($_GET['state']) && is_string($_GET['state'])) {
    $pending = $_SESSION['lp_crosspost_oauth'] ?? [];
    $serviceId = '';

    foreach (is_array($pending) ? $pending : [] as $pendingId => $pendingState) {
        if (hash_equals((string) $pendingState, $_GET['state'])) {
            $serviceId = (string) $pendingId;
        }
    }

    if (!isset($providers[$serviceId])) {
        $error = 'That connection request expired. Please try connecting again.';
    } else {
        unset($_SESSION['lp_crosspost_oauth'][$serviceId]);

        try {
            $providers[$serviceId]->completeConnection($_GET, $redirectUri);
            header('Location: ' . $settingsUrl . '?connected=1');
            exit;
        } catch (CrosspostException $exception) {
            error_log('[crosspost] Connecting ' . $serviceId . ': ' . $exception->getMessage() . ' ' . $exception->detail);
            $error = $exception->getMessage();
        }
    }
}
?>
<h1 class="lp-admin__title">Crossposter Settings</h1>

<?php if (isset($_GET['saved'])): ?>
    <div class="lp-alert lp-alert--success">Saved.</div>
<?php elseif (isset($_GET['connected'])): ?>
    <div class="lp-alert lp-alert--success">Connected.</div>
<?php endif; ?>

<?php if ($error !== null): ?>
    <div class="lp-alert lp-alert--error"><?= esc_html($error) ?></div>
<?php endif; ?>

<?php foreach ($providers as $id => $provider): ?>
    <section class="lp-admin__panel">
        <h2><?= esc_html($provider->label()) ?></h2>
        <p class="lp-field__hint"><?= esc_html($provider->setupHelp($redirectUri)) ?></p>

        <form method="post" action="<?= esc_url($settingsUrl) ?>">
            <?= Csrf::field('crosspost_settings_' . $id) ?>
            <input type="hidden" name="form" value="crosspost_settings">
            <input type="hidden" name="service" value="<?= esc_attr($id) ?>">

            <?php foreach ($provider->fields() as $field): ?>
                <p class="lp-field">
                    <label for="crosspost-<?= esc_attr($id . '-' . $field->key) ?>"><?= esc_html($field->label) ?></label>
                    <input
                        type="<?= $field->secret ? 'password' : 'text' ?>"
                        id="crosspost-<?= esc_attr($id . '-' . $field->key) ?>"
                        name="fields[<?= esc_attr($field->key) ?>]"
                        value="<?= esc_attr($provider->fieldValue($field->key)) ?>"
                        autocomplete="<?= $field->secret ? 'new-password' : 'off' ?>"
                    >
                    <?php if ($field->secret && $provider->hasSecret($field->key)): ?>
                        <span class="lp-field__hint">Saved. Leave blank to keep it.</span>
                    <?php endif; ?>
                    <?php if ($field->hint !== ''): ?>
                        <span class="lp-field__hint"><?= esc_html($field->hint) ?></span>
                    <?php endif; ?>
                </p>
            <?php endforeach; ?>

            <button type="submit" class="lp-button lp-button--primary">Save</button>
        </form>

        <?php if ($provider->features()->tags): ?>
            <form method="post" action="<?= esc_url($settingsUrl) ?>">
                <?= Csrf::field('crosspost_default_tags_' . $id) ?>
                <input type="hidden" name="form" value="crosspost_default_tags">
                <input type="hidden" name="service" value="<?= esc_attr($id) ?>">
                <p class="lp-field">
                    <label for="crosspost-<?= esc_attr($id) ?>-default-tags">Default tags</label>
                    <input type="text" id="crosspost-<?= esc_attr($id) ?>-default-tags" name="default_tags" value="<?= esc_attr((string) $kernel->config->option(EditorActions::defaultTagsOption($id), '')) ?>">
                    <span class="lp-field__hint">Separated by commas. Added to every post sent to <?= esc_html($provider->label()) ?>.</span>
                </p>
                <button type="submit" class="lp-button lp-button--secondary">Save tags</button>
            </form>
        <?php endif; ?>

        <?php if ($provider->isConnected()): ?>
            <form method="post" action="<?= esc_url($settingsUrl) ?>">
                <?= Csrf::field('crosspost_destination_' . $id) ?>
                <input type="hidden" name="form" value="crosspost_destination">
                <input type="hidden" name="service" value="<?= esc_attr($id) ?>">
                <p class="lp-field">
                    <label for="crosspost-<?= esc_attr($id) ?>-destination">Post to</label>
                    <select id="crosspost-<?= esc_attr($id) ?>-destination" name="destination">
                        <?php foreach ($provider->destinations() as $value => $label): ?>
                            <option value="<?= esc_attr((string) $value) ?>" <?= $provider->destination() === (string) $value ? 'selected' : '' ?>><?= esc_html($label) ?></option>
                        <?php endforeach; ?>
                    </select>
                </p>
                <button type="submit" class="lp-button lp-button--secondary">Save choice</button>
            </form>

            <form method="post" action="<?= esc_url($settingsUrl) ?>" data-lp-confirm="Disconnect <?= esc_attr($provider->label()) ?>?">
                <?= Csrf::field('crosspost_disconnect_' . $id) ?>
                <input type="hidden" name="form" value="crosspost_disconnect">
                <input type="hidden" name="service" value="<?= esc_attr($id) ?>">
                <p><button type="submit" class="lp-button lp-button--danger">Disconnect</button></p>
            </form>
        <?php elseif ($provider->isConfigured()): ?>
            <?php
            // A link rather than a form, because the Content-Security-Policy stops a form redirecting off-site.
            $state = bin2hex(random_bytes(16));
            $_SESSION['lp_crosspost_oauth'][$id] = $state;
            ?>
            <p><a class="lp-button lp-button--secondary" href="<?= esc_url($provider->authorizationUrl($redirectUri, $state)) ?>">Connect <?= esc_html($provider->label()) ?></a></p>
        <?php endif; ?>
    </section>
<?php endforeach; ?>
