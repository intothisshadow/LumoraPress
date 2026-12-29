<?php

/**
 * Hands a visitor's browser the per-visitor values a cached comment form cannot carry.
 *
 * @package LumoraPress
 * @subpackage Controllers
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.7.0
 */

declare(strict_types=1);

namespace LumoraPress\Controllers;

use LumoraPress\Core\Security\Csrf;
use LumoraPress\Core\Security\FormTiming;

/**
 * A post page is stored once and served to every guest, so its comment forms
 * are empty shells. assets/js/comments.js posts the forms' action names here
 * and fills in the session token, the signed form timestamp and the saved
 * commenter details. The answer is never cacheable, and only comment form
 * actions are accepted so the endpoint can't mint tokens for anything else.
 */
final class CommentFormTokenController
{
    private const ACTION_PATTERN = '/^comment_submit_(?:page_)?\d+_(?:root|\d+)$/';

    // One page has a form per comment at most; the cap only bounds a hostile request.
    private const MAX_ACTIONS = 200;

    public function issue(): void
    {
        $requested = $_POST['actions'] ?? [];
        $tokens = [];

        foreach (is_array($requested) ? array_slice($requested, 0, self::MAX_ACTIONS) : [] as $action) {
            if (is_string($action) && preg_match(self::ACTION_PATTERN, $action) === 1) {
                $tokens[$action] = Csrf::token($action);
            }
        }

        $timing = FormTiming::values();

        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store, private');

        // Sent as JSON with nosniff; the cookie values only go back to the visitor who sent them, into form fields.
        /**
         * @psalm-taint-escape html
         * @psalm-taint-escape has_quotes
         */
        $json = json_encode([
            'tokens' => (object) $tokens,
            'form_time' => $timing['time'],
            'form_time_hmac' => $timing['hmac'],
            'saved' => [
                'guest_name' => $this->cookie('lp_commenter_name'),
                'guest_email' => $this->cookie('lp_commenter_email'),
                'guest_url' => $this->cookie('lp_commenter_url'),
            ],
        ], JSON_THROW_ON_ERROR);

        echo $json;
    }

    private function cookie(string $name): string
    {
        return is_string($_COOKIE[$name] ?? null) ? $_COOKIE[$name] : '';
    }
}
