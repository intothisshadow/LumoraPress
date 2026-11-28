<?php

/**
 * Removes the Contact Forms plugin's data when it is deleted with data removal chosen.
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
    'erases' => 'All forms, all submissions, uploaded attachments, notifications about new messages, and spam protection settings including CAPTCHA keys.',
    'backup' => 'To keep a copy, cancel, activate Contact Forms and export CSV or JSON from Contact Forms › Submissions. That export doesn’t cover form definitions or uploaded attachments, so also make a database backup and copy the storage/contact-form-uploads folder.',
    'run' => static function (UninstallContext $context): void {
        $context->emptyTables('contact_form_submissions', 'contact_forms');
        $context->deleteOptions(
            'contact_forms_recaptcha_enabled',
            'contact_forms_recaptcha_site_key',
            'contact_forms_recaptcha_secret_key',
            'contact_forms_turnstile_enabled',
            'contact_forms_turnstile_site_key',
            'contact_forms_turnstile_secret_key',
            'contact_forms_use_akismet',
        );
        $context->deleteNotifications('contact_message');
        $context->removeStorage('contact-form-uploads');
    },
];
