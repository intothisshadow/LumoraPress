<?php

/**
 * Lists the recorded fatal errors for plugins or themes, with actions to resolve them.
 *
 * @package LumoraPress
 * @subpackage Admin
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

use LumoraPress\Core\Recovery\ExtensionType;
use LumoraPress\Core\Security\Csrf;

/** @var \LumoraPress\Core\Kernel $kernel */
/** @var ExtensionType $recoveryType */
if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}

$extensionErrors = $kernel->recoveryStore->errors($recoveryType);
$extensionScreen = admin_url($recoveryType === ExtensionType::Plugin ? 'plugins' : 'appearance/themes');
?>
<?php foreach ($extensionErrors as $extensionError): ?>
    <div class="lp-alert lp-alert--error lp-extension-error" role="alert">
        <p>
            <strong>The <?= esc_html($recoveryType->value) ?> &ldquo;<?= esc_html($extensionError['slug']) ?>&rdquo; caused a critical error</strong>
            on <?= esc_html(date('Y-m-d H:i', $extensionError['time'])) ?>.
        </p>
        <p><?= esc_html($extensionError['message']) ?> (<?= esc_html($extensionError['file']) ?>, line <?= (int) $extensionError['line'] ?>)</p>
        <form method="post" action="<?= esc_url($extensionScreen) ?>" class="lp-admin__inline-form">
            <?= Csrf::field('resume_' . $recoveryType->value . '_' . $extensionError['slug']) ?>
            <input type="hidden" name="form" value="resume_<?= esc_attr($recoveryType->value) ?>">
            <input type="hidden" name="slug" value="<?= esc_attr($extensionError['slug']) ?>">
            <button type="submit" class="lp-button lp-button--secondary">Resume</button>
        </form>
        <?php if ($recoveryType === ExtensionType::Plugin): ?>
            <form method="post" action="<?= esc_url($extensionScreen) ?>" class="lp-admin__inline-form">
                <?= Csrf::field('deactivate_plugin_notice_' . $extensionError['slug']) ?>
                <input type="hidden" name="form" value="deactivate_plugin">
                <input type="hidden" name="origin" value="notice">
                <input type="hidden" name="slug" value="<?= esc_attr($extensionError['slug']) ?>">
                <button type="submit" class="lp-button lp-button--danger">Deactivate</button>
            </form>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
