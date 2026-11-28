<?php

/**
 * Tracks whether the current browser session is in recovery mode.
 *
 * @package LumoraPress
 * @subpackage Recovery
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Recovery;

/**
 * Opening the emailed link only pauses failing extensions for that session, so
 * the sign-in page works. It grants no access: recovery mode proper starts after
 * a normal administrator sign-in, which also uses up the link.
 */
final class RecoverySession
{
    private const TOKEN_KEY = 'lp_recovery_token';

    private const ACTIVE_KEY = 'lp_recovery_mode';

    public function __construct(private readonly RecoveryStore $store)
    {
    }

    public function acceptLink(string $token): bool
    {
        if (!$this->store->verifyToken($token)) {
            return false;
        }

        $_SESSION[self::TOKEN_KEY] = $token;

        return true;
    }

    public function isActive(): bool
    {
        return ($_SESSION[self::ACTIVE_KEY] ?? false) === true;
    }

    /**
     * Whether failing extensions should be left unloaded for this request.
     */
    public function pausesExtensions(): bool
    {
        if ($this->isActive()) {
            return true;
        }

        $token = $_SESSION[self::TOKEN_KEY] ?? null;

        return is_string($token) && $this->store->verifyToken($token);
    }

    /**
     * Called once a user is signed in.
     */
    public function signedIn(bool $isAdministrator): void
    {
        $token = $_SESSION[self::TOKEN_KEY] ?? null;

        if (!$isAdministrator) {
            $this->end();

            return;
        }

        if (is_string($token) && $this->store->verifyToken($token)) {
            $_SESSION[self::ACTIVE_KEY] = true;
            $this->store->consumeToken();
        }

        unset($_SESSION[self::TOKEN_KEY]);
    }

    public function end(): void
    {
        unset($_SESSION[self::ACTIVE_KEY], $_SESSION[self::TOKEN_KEY]);
    }
}
