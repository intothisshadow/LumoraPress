<?php

/**
 * Locates and renders classic PHP theme templates (header.php, footer.php, sidebar.php, single.php, page.php, etc.).
 *
 * @package LumoraPress
 * @subpackage Themes
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Theme;

use LumoraPress\Core\Filesystem\DirectoryName;
use RuntimeException;

/**
 * All public-facing HTML rendering goes through this class.
 */
final class ThemeRenderer
{
    private ?string $activeTheme = null;

    private bool $functionsLoaded = false;

    public function __construct(
        private readonly string $themesPath,
        private readonly string $themesUrl,
    ) {
    }

    public function hasTheme(string $theme): bool
    {
        return DirectoryName::isValid($theme) && is_file(rtrim($this->themesPath, '/') . '/' . DirectoryName::assertValid($theme) . '/style.css');
    }

    /**
     * @throws \InvalidArgumentException for a slug that isn't a single directory name;
     *                                   ThemeBoot then falls back to the default theme
     */
    public function setActiveTheme(string $theme): void
    {
        $this->activeTheme = DirectoryName::assertValid($theme);
        $this->functionsLoaded = false;
    }

    public function activeTheme(): ?string
    {
        return $this->activeTheme;
    }

    public function themePath(): string
    {
        if ($this->activeTheme === null) {
            throw new RuntimeException('No active theme has been set.');
        }

        return rtrim($this->themesPath, '/') . '/' . $this->activeTheme;
    }

    /**
     * Appends `?v={mtime}` when $path resolves to a real file on disk — a
     * cache-busting query string that updates automatically whenever the
     * file changes, with no version-number bookkeeping needed.
     */
    public function themeUrl(string $path = ''): string
    {
        if ($this->activeTheme === null) {
            throw new RuntimeException('No active theme has been set.');
        }

        $base = rtrim($this->themesUrl, '/') . '/' . $this->activeTheme;

        if ($path === '') {
            return $base;
        }

        $relativePath = ltrim($path, '/');
        $absolutePath = $this->themePath() . '/' . $relativePath;
        $mtime = is_file($absolutePath) ? filemtime($absolutePath) : false;

        return $base . '/' . $relativePath . ($mtime !== false ? '?v=' . $mtime : '');
    }

    public function locateTemplate(string $template): ?string
    {
        $path = $this->themePath() . '/' . ltrim($template, '/');

        return is_file($path) ? $path : null;
    }

    public function loadFunctions(): void
    {
        if ($this->functionsLoaded) {
            return;
        }

        $file = $this->themePath() . '/functions.php';

        if (is_file($file)) {
            require $file;
        }

        $this->functionsLoaded = true;
    }

    /**
     * @param array<string, mixed> $vars
     */
    public function render(string $template, array $vars = []): void
    {
        $path = $this->locateTemplate($template);

        if ($path === null) {
            throw new RuntimeException("Theme template not found: {$template}");
        }

        $this->includeTemplate($path, $vars);
    }

    /**
     * Renders the first of $templates that the active theme actually
     * provides, falling back through the rest in order — a small,
     * WordPress-style template hierarchy for the handful of archive
     * types that want it (e.g. `tag.php` overriding the generic
     * `archive.php` for tag archives specifically), without every theme
     * needing to supply the more specific file. The last entry should
     * always be a template every theme is required to ship (e.g.
     * `archive.php`), so this only ever throws under the same
     * "theme is missing a required file" condition render() already does.
     *
     * @param array<int, string> $templates
     * @param array<string, mixed> $vars
     */
    public function renderFirstAvailable(array $templates, array $vars = []): void
    {
        foreach ($templates as $template) {
            $path = $this->locateTemplate($template);

            if ($path !== null) {
                $this->includeTemplate($path, $vars);

                return;
            }
        }

        throw new RuntimeException('Theme template not found: ' . implode(', ', $templates));
    }

    /**
     * @param array<string, mixed> $vars
     */
    public function renderPartial(string $partial, array $vars = []): void
    {
        $path = $this->locateTemplate($partial . '.php');

        if ($path === null) {
            return;
        }

        $this->includeTemplate($path, $vars);
    }

    /**
     * @param array<string, mixed> $vars
     */
    private function includeTemplate(string $path, array $vars): void
    {
        extract($vars, EXTR_SKIP);

        require $path;
    }
}
