<?php

/**
 * One service's form for the Crossposter panel, printed outside the editor's form.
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

use LumoraPress\Core\Security\Csrf;
use LumoraPress\Plugins\Crossposter\EditorActions;

/** @var \LumoraPress\Models\Post $post */
/** @var string $id */
?>
<form id="<?= esc_attr(EditorActions::formId($id)) ?>" method="post" action="<?= esc_url(admin_url('posts/new')) ?>">
    <?= Csrf::field(EditorActions::csrfAction($id, $post->id)) ?>
    <input type="hidden" name="form" value="<?= esc_attr(EditorActions::FORM) ?>">
    <input type="hidden" name="id" value="<?= (int) $post->id ?>">
    <input type="hidden" name="service" value="<?= esc_attr($id) ?>">
</form>
