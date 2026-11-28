<?php

/**
 * POST-handling logic for the admin Appearance &rsaquo; Themes screen.
 *
 * @package LumoraPress
 * @subpackage Controllers
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.6.0
 */

declare(strict_types=1);

namespace LumoraPress\Controllers\Admin;

use LumoraPress\Core\Recovery\ExtensionType;
use LumoraPress\Core\Recovery\FatalErrorReporter;
use LumoraPress\Core\Recovery\RecoveryStore;
use LumoraPress\Core\Theme\ThemeBoot;
use LumoraPress\Core\Theme\ThemeBootResult;
use LumoraPress\Core\PressConfig;
use LumoraPress\Core\Security\Csrf;
use LumoraPress\Core\Theme\ThemeCompatibility;
use LumoraPress\Core\Theme\ThemeInfo;
use LumoraPress\Core\Theme\ThemeRegistry;
use LumoraPress\Services\ThemeInstaller;

/**
 * POST-handling logic for the admin Appearance > Themes screen. The
 * view stays a thin wrapper: reads $_POST/$_FILES, calls a method here,
 * and turns the returned AdminActionResult into a redirect or an error.
 *
 * Every CSRF action name is scoped per-slug — a shared name across
 * every theme card's form would let one theme's request invalidate
 * another's token.
 */
final class ThemesController
{
    public const PENDING_THEME_KEY = 'lp_pending_theme';

    public function __construct(
        private readonly ThemeRegistry $themes,
        private readonly ThemeInstaller $themeInstaller,
        private readonly PressConfig $config,
        private readonly ThemeCompatibility $compatibility,
        private readonly ?FatalErrorReporter $reporter = null,
        private readonly ?RecoveryStore $recovery = null,
    ) {
    }

    /**
     * @param array<string, mixed> $post
     */
    public function activateTheme(array $post, ?string $csrfToken): AdminActionResult
    {
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('activate_theme_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        $known = array_filter($this->themes->discover(), static fn (ThemeInfo $info): bool => $info->slug === $slug);

        if ($known === []) {
            return AdminActionResult::error('That theme could not be found.');
        }

        $problems = $this->compatibility->problemsFor(reset($known));

        if ($problems !== []) {
            return AdminActionResult::error(sprintf('"%s" can\'t be activated on this site. %s', reset($known)->name, implode(' ', $problems)));
        }

        // With a reporter the theme is test-loaded on the next request before it is saved.
        if ($this->reporter !== null) {
            $_SESSION[self::PENDING_THEME_KEY] = $slug;

            return AdminActionResult::redirect(admin_url('appearance/themes') . '?lp_activate_theme=1');
        }

        $this->config->setOption('active_theme', $slug);

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?saved=1');
    }

    /**
     * Finishes an activation on the request that test-loaded the theme. Returns
     * null when there is none to finish.
     */
    public function completeActivation(ThemeBootResult $boot): ?AdminActionResult
    {
        $slug = $_SESSION[self::PENDING_THEME_KEY] ?? null;
        unset($_SESSION[self::PENDING_THEME_KEY]);
        $failure = $this->reporter?->takeActivationError();

        if ($failure !== null) {
            return AdminActionResult::error('The theme was not activated because it caused a fatal error: ' . $failure);
        }

        if (!is_string($slug) || $boot->pendingSlug !== $slug) {
            return null;
        }

        $this->config->setOption('active_theme', $slug);
        $this->recovery?->clear(ExtensionType::Theme, $slug);

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?saved=1');
    }

    /**
     * Saves the fallback theme in place of an active theme with missing files.
     * Only ever called for an administrator on the Themes screen.
     */
    public function revertBrokenTheme(ThemeBootResult $boot): ?AdminActionResult
    {
        if (
            $boot->missingFiles === []
            || $boot->configuredSlug === ThemeBoot::FALLBACK_THEME
            || $this->compatibility->missingFiles(ThemeBoot::FALLBACK_THEME) !== []
        ) {
            return null;
        }

        $this->config->setOption('active_theme', ThemeBoot::FALLBACK_THEME);
        $this->recovery?->clear(ExtensionType::Theme, $boot->configuredSlug);

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?' . http_build_query([
            'theme_reverted' => $boot->configuredSlug,
            'missing' => implode(', ', $boot->missingFiles),
        ]));
    }

    /**
     * Forgets a recorded failure so recovery mode stops replacing the theme.
     *
     * @param array<string, mixed> $post
     */
    public function resumeTheme(array $post, ?string $csrfToken): AdminActionResult
    {
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('resume_theme_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        $this->recovery?->clear(ExtensionType::Theme, $slug);

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?resumed=1');
    }

    // The saved theme counts too: recovery mode or a fallback may be rendering another one.
    private function isInUse(ThemeInfo $theme): bool
    {
        return $theme->isActive || $theme->slug === (string) $this->config->option('active_theme', '');
    }

    /**
     * @param array<string, mixed> $post
     */
    public function deleteTheme(array $post, ?string $csrfToken): AdminActionResult
    {
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('delete_theme_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        $target = null;

        foreach ($this->themes->discover() as $info) {
            if ($info->slug === $slug) {
                $target = $info;

                break;
            }
        }

        if ($target === null) {
            return AdminActionResult::error('That theme could not be found.');
        }

        if ($this->isInUse($target)) {
            return AdminActionResult::error('The active theme cannot be deleted. Activate a different theme first.');
        }

        if ($slug === ThemeBoot::FALLBACK_THEME) {
            return AdminActionResult::error('This theme cannot be deleted: Lumora Press uses it when another theme stops working.');
        }

        try {
            $this->themeInstaller->delete($slug);
        } catch (\Throwable $exception) {
            return AdminActionResult::error($exception->getMessage());
        }

        $this->recovery?->clear(ExtensionType::Theme, $slug);

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?deleted=1');
    }

    /**
     * Bulk counterpart to deleteTheme() — skips (never errors on)
     * anything active or already gone, so one bad slug doesn't abort the rest.
     *
     * @param array<string, mixed> $post
     */
    public function bulkDeleteThemes(array $post, ?string $csrfToken): AdminActionResult
    {
        if (!Csrf::verify('bulk_delete_themes', $csrfToken)) {
            return $this->invalidRequest();
        }

        $slugs = array_values(array_unique(array_map('strval', (array) ($post['theme_slugs'] ?? []))));

        if ($slugs === []) {
            return AdminActionResult::error('Select at least one theme.');
        }

        $themesBySlug = [];

        foreach ($this->themes->discover() as $info) {
            $themesBySlug[$info->slug] = $info;
        }

        $deletedCount = 0;
        $skippedCount = 0;

        foreach ($slugs as $slug) {
            $target = $themesBySlug[$slug] ?? null;

            if ($target === null || $this->isInUse($target) || $slug === ThemeBoot::FALLBACK_THEME) {
                $skippedCount++;

                continue;
            }

            try {
                $this->themeInstaller->delete($slug);
                $deletedCount++;
            } catch (\Throwable) {
                $skippedCount++;
            }
        }

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?bulk_deleted=' . $deletedCount . '&bulk_skipped=' . $skippedCount);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     */
    public function updateTheme(array $post, array $files, ?string $csrfToken): AdminActionResult
    {
        $slug = trim((string) ($post['slug'] ?? ''));

        if (!Csrf::verify('update_theme_' . $slug, $csrfToken)) {
            return $this->invalidRequest();
        }

        if (!isset($files['theme_zip']) || $files['theme_zip']['error'] === UPLOAD_ERR_NO_FILE) {
            return AdminActionResult::error('Please choose a ZIP file to upload.');
        }

        if ($files['theme_zip']['error'] !== UPLOAD_ERR_OK) {
            return AdminActionResult::error('The file upload failed. Please try again.');
        }

        try {
            $updated = $this->themeInstaller->update($files['theme_zip']['tmp_name'], $slug);
        } catch (\Throwable $exception) {
            return AdminActionResult::error($exception->getMessage());
        }

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?updated=' . urlencode($updated->name));
    }

    /**
     * @param array<string, mixed> $files
     */
    public function installTheme(array $files, ?string $csrfToken): AdminActionResult
    {
        if (!Csrf::verify('install_theme', $csrfToken)) {
            return $this->invalidRequest();
        }

        if (!isset($files['theme_zip']) || $files['theme_zip']['error'] === UPLOAD_ERR_NO_FILE) {
            return AdminActionResult::error('Please choose a ZIP file to upload.');
        }

        if ($files['theme_zip']['error'] !== UPLOAD_ERR_OK) {
            return AdminActionResult::error('The file upload failed. Please try again.');
        }

        try {
            $installed = $this->themeInstaller->install($files['theme_zip']['tmp_name']);
        } catch (\Throwable $exception) {
            return AdminActionResult::error($exception->getMessage());
        }

        return AdminActionResult::redirect(admin_url('appearance/themes') . '?installed=' . urlencode($installed->name));
    }

    /**
     * A failed CSRF check gets an actual error message rather than
     * silently falling through to a normal re-render.
     */
    private function invalidRequest(): AdminActionResult
    {
        return AdminActionResult::error('Your session expired or the request could not be verified. Please try again.');
    }
}
