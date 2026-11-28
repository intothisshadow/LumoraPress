<?php

/**
 * Selects and loads the theme for a request, falling back to the bundled theme when it can't be used.
 *
 * @package LumoraPress
 * @subpackage Themes
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Theme;

use LumoraPress\Core\Hooks\HookManager;
use LumoraPress\Core\Recovery\ExtensionType;
use LumoraPress\Core\Recovery\FatalErrorReporter;
use Throwable;

final class ThemeBoot
{
    public const FALLBACK_THEME = 'lumora-classic';

    public function __construct(
        private readonly ThemeRenderer $renderer,
        private readonly ThemeCompatibility $compatibility,
        private readonly HookManager $hooks,
        private readonly FatalErrorReporter $reporter,
    ) {
    }

    /**
     * Never changes the saved active theme: only an administrator's visit to the
     * Themes screen does that.
     *
     * @param array<int, string> $pausedSlugs Themes held back by recovery mode.
     * @param ?string $pendingSlug A theme being activated, test-loaded in place of the configured one.
     */
    public function boot(string $configuredSlug, array $pausedSlugs = [], ?string $pendingSlug = null, string $activationRedirect = ''): ThemeBootResult
    {
        $missing = $this->compatibility->missingFiles($configuredSlug);

        if ($pendingSlug !== null) {
            $this->reporter->beginActivation($activationRedirect);

            try {
                $this->load($pendingSlug);

                return new ThemeBootResult($pendingSlug, $configuredSlug, $missing, $pendingSlug);
            } catch (Throwable $exception) {
                $this->reporter->rememberActivationError($this->reporter->describe($exception));
            } finally {
                $this->reporter->endActivation();
            }
        }

        $slug = $missing !== [] || in_array($configuredSlug, $pausedSlugs, true)
            ? self::FALLBACK_THEME
            : $configuredSlug;

        try {
            $this->load($slug);
        } catch (Throwable $exception) {
            $this->reporter->report($exception, ['type' => ExtensionType::Theme, 'slug' => $slug]);

            if ($slug !== self::FALLBACK_THEME) {
                $slug = self::FALLBACK_THEME;

                try {
                    $this->load($slug);
                } catch (Throwable $fallbackException) {
                    $this->reporter->report($fallbackException, ['type' => ExtensionType::Theme, 'slug' => $slug]);
                }
            }
        }

        return new ThemeBootResult($slug, $configuredSlug, $missing);
    }

    /**
     * Hooks registered before a failure are dropped, since they may depend on
     * code that never got defined.
     */
    private function load(string $slug): void
    {
        $snapshot = $this->hooks->snapshot();
        $this->renderer->setActiveTheme($slug);

        try {
            $this->renderer->loadFunctions();
        } catch (Throwable $exception) {
            $this->hooks->restore($snapshot);

            throw $exception;
        }
    }
}
