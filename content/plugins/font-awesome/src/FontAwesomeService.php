<?php

/**
 * Core logic for the bundled Font Awesome plugin: settings, CDN/self-hosted CSS URLs, and icon markup rendering.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Plugins\FontAwesome;

use LumoraPress\Core\ActiveConfig;
use LumoraPress\Core\Errors\QuietCall;
use LumoraPress\Core\Security\Csrf;
use LumoraPress\Core\Theme\ActiveTheme;
use RuntimeException;

/**
 * Resolves settings, builds the CDN/self-hosted CSS URL(s), and renders `<i>`
 * markup for the `[icon]` shortcode and `lp_icon()`. Deliberately
 * hook-agnostic (see font-awesome.php) so it's unit-testable standalone.
 */
final class FontAwesomeService
{
    private const OPTION_KEY = 'font_awesome_settings';

    public const DEFAULT_VERSION = '6.5.2';

    private const SHORTCODE_PATTERN = '/\[icon\s+([^\]]*)\]/i';

    /** Bundled icon metadata (data/icons.php) the admin icon picker searches. */
    private const ICON_DATA_PATH = __DIR__ . '/../data/icons.php';

    /** Cached, request-independent copy of the same data, rebuilt whenever the source file changes (see loadIconIndex()). */
    private const ICON_CACHE_PATH_SUFFIX = '/storage/cache/font-awesome-icons.json';

    private const ICON_QUERY_PAGE_SIZE = 60;

    private const ALLOWED_SIZES = ['xs', 'sm', 'lg', '1x', '2x', '3x', '4x', '5x', '6x', '7x', '8x', '9x', '10x'];

    private const ALLOWED_ROTATIONS = ['90', '180', '270'];

    private const ALLOWED_FLIPS = ['horizontal', 'vertical', 'both'];

    private const ALLOWED_ANIMATIONS = ['spin', 'spin-pulse', 'spin-reverse', 'pulse', 'beat', 'beat-fade', 'fade', 'bounce', 'shake'];

    /** @var array<string, string> style keyword => Font Awesome 6 class prefix */
    private const ALLOWED_STYLES = [
        'solid' => 'fa-solid',
        'regular' => 'fa-regular',
        'brands' => 'fa-brands',
        'light' => 'fa-light',
        'thin' => 'fa-thin',
        'duotone' => 'fa-duotone',
    ];

    private static ?self $instance = null;

    // Set by markUsed() when an icon actually renders. Not used to gate
    // output (see printHeadLinks()) — kept for a future diagnostics page.
    private bool $used = false;

    /** @var array<string, array{label: string}> */
    private array $iconPacks = [];

    // Set at plugin load time via configurePluginsPath(). Left null in unit
    // tests, where detectConflicts() just skips the plugin-scan half.
    private ?string $pluginsPath = null;

    /** @var array{enabled: bool, delivery: string, version: string, self_hosted_url: string, compatibility_mode: bool}|null */
    private ?array $settingsCache = null;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    private function __construct()
    {
    }

    public function registerIconPack(string $key, array $config): void
    {
        $this->iconPacks[$key] = ['label' => (string) ($config['label'] ?? $key)];
    }

    /**
     * @return array<int, string>
     */
    public function iconPackKeys(): array
    {
        return array_keys($this->iconPacks);
    }

    public function configurePluginsPath(string $pluginsPath): void
    {
        $this->pluginsPath = rtrim($pluginsPath, '/');
    }

    /**
     * Heuristic duplicate-loading check: scans the theme's own files and
     * other active plugins for a hardcoded Font Awesome reference, so a
     * bundled copy loading alongside this plugin is at least visible.
     * Detection only — removing the duplicate stays a human action.
     *
     * @return array<int, array{source: string, file: string}>
     */
    public function detectConflicts(): array
    {
        $conflicts = [];

        $themePath = null;
        $themeLabel = 'active theme';

        try {
            $themePath = ActiveTheme::instance()->themePath();
            $themeLabel = ActiveTheme::instance()->activeTheme() ?? $themeLabel;
        } catch (RuntimeException) {
            // No theme bound to this request (e.g. a CLI/test context) — nothing to scan.
        }

        if ($themePath !== null) {
            foreach (['header.php', 'footer.php', 'functions.php', 'style.css'] as $file) {
                if ($this->fileMentionsFontAwesome($themePath . '/' . $file)) {
                    $conflicts[] = ['source' => "Theme: {$themeLabel}", 'file' => $file];
                }
            }
        }

        if ($this->pluginsPath !== null) {
            foreach ($this->activePluginSlugs() as $slug) {
                if ($slug === 'font-awesome') {
                    continue;
                }

                $mainFile = $this->pluginsPath . '/' . $slug . '/' . $slug . '.php';

                if ($this->fileMentionsFontAwesome($mainFile)) {
                    $conflicts[] = ['source' => "Plugin: {$slug}", 'file' => $slug . '.php'];
                }
            }
        }

        return $conflicts;
    }

    /**
     * @return array<int, string>
     */
    private function activePluginSlugs(): array
    {
        $stored = ActiveConfig::instance()->option('active_plugins', '[]');
        $decoded = is_string($stored) ? json_decode($stored, true) : null;

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_filter($decoded, 'is_string'));
    }

    private function fileMentionsFontAwesome(string $path): bool
    {
        if (!is_file($path) || !is_readable($path)) {
            return false;
        }

        // Always a file inside the active theme, whose folder name is validated; never a remote address.
        /**
         * @psalm-taint-escape ssrf
         * @psalm-taint-escape file
         * @psalm-taint-escape url_component
         * @psalm-taint-escape url_path
         */
        $file = $path;
        $contents = file_get_contents($file);

        return $contents !== false && preg_match('/font[\s\-]?awesome/i', $this->stripComments($contents)) === 1;
    }

    /**
     * Strips block comments before scanning — docblocks cross-referencing
     * other plugins by name otherwise flag as false conflicts. Doesn't also
     * strip `//` comments, since a real CDN URL contains its own "//".
     */
    private function stripComments(string $contents): string
    {
        return preg_replace('#/\*.*?\*/#s', '', $contents) ?? $contents;
    }

    /**
     * Icon-picker search: filters the bundled/cached icon metadata by
     * name/label/keyword, case-insensitively.
     *
     * @return array{items: array<int, array{name: string, label: string, category: string, style: string}>, total: int}
     */
    public function searchIcons(string $term, int $limit = self::ICON_QUERY_PAGE_SIZE, int $offset = 0): array
    {
        $term = strtolower(trim($term));
        $icons = $this->loadIconIndex();

        if ($term !== '') {
            $icons = array_values(array_filter($icons, static function (array $icon) use ($term): bool {
                if (str_contains(strtolower($icon['name']), $term) || str_contains(strtolower($icon['label']), $term)) {
                    return true;
                }

                foreach ($icon['keywords'] as $keyword) {
                    if (str_contains(strtolower($keyword), $term)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        return [
            'items' => array_slice($icons, max(0, $offset), max(0, $limit)),
            'total' => count($icons),
        ];
    }

    /**
     * The icon picker's AJAX sub-action: echoes JSON and hands back a fresh
     * CSRF token each response, since the picker re-fires on every keystroke.
     *
     * @param array<string, mixed> $post
     */
    public function queryIconsForPicker(array $post, ?string $csrfToken): void
    {
        if (!Csrf::verify('font_awesome_icon_query', $csrfToken)) {
            http_response_code(403);
            echo json_encode(['error' => 'Not permitted.']);

            return;
        }

        $term = trim((string) ($post['term'] ?? ''));
        $page = max(1, (int) ($post['page'] ?? 1));

        $result = $this->searchIcons($term, self::ICON_QUERY_PAGE_SIZE, ($page - 1) * self::ICON_QUERY_PAGE_SIZE);

        echo json_encode([
            'items' => $result['items'],
            'total' => $result['total'],
            'csrfToken' => Csrf::token('font_awesome_icon_query'),
        ]);
    }

    /**
     * Caches the parsed icon metadata to a JSON file under storage/cache/,
     * invalidated by comparing the source file's mtime. Degrades to reading
     * the bundled file directly, uncached, when $pluginsPath isn't configured.
     *
     * @return array<int, array{name: string, label: string, category: string, keywords: array<int, string>, style: string}>
     */
    private function loadIconIndex(): array
    {
        $sourceMTime = is_file(self::ICON_DATA_PATH) ? (int) filemtime(self::ICON_DATA_PATH) : 0;
        $cachePath = $this->iconCachePath();

        if ($cachePath !== null) {
            $cached = $this->readIconCache($cachePath);

            if ($cached !== null && ($cached['sourceMTime'] ?? null) === $sourceMTime) {
                return $cached['icons'];
            }
        }

        $icons = $this->normalizeIcons(is_file(self::ICON_DATA_PATH) ? (require self::ICON_DATA_PATH) : []);

        if ($cachePath !== null) {
            $this->writeIconCache($cachePath, $sourceMTime, $icons);
        }

        return $icons;
    }

    /**
     * @param array<int, array{name: string, label: string, category: string, keywords: array<int, string>, style?: string}> $rawIcons
     * @return array<int, array{name: string, label: string, category: string, keywords: array<int, string>, style: string}>
     */
    private function normalizeIcons(array $rawIcons): array
    {
        return array_map(static fn (array $icon): array => [
            'name' => (string) $icon['name'],
            'label' => (string) $icon['label'],
            'category' => (string) $icon['category'],
            'keywords' => array_values(array_map('strval', $icon['keywords'])),
            'style' => (string) ($icon['style'] ?? 'solid'),
        ], $rawIcons);
    }

    private function iconCachePath(): ?string
    {
        if ($this->pluginsPath === null) {
            return null;
        }

        // $this->pluginsPath is {installRoot}/content/plugins; two levels up recovers the install root.
        return dirname($this->pluginsPath, 2) . self::ICON_CACHE_PATH_SUFFIX;
    }

    /**
     * @return array{sourceMTime: int, icons: array<int, array{name: string, label: string, category: string, keywords: array<int, string>, style: string}>}|null
     */
    private function readIconCache(string $path): ?array
    {
        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $contents = file_get_contents($path);
        $decoded = $contents !== false ? json_decode($contents, true) : null;

        if (!is_array($decoded) || !isset($decoded['sourceMTime'], $decoded['icons']) || !is_array($decoded['icons'])) {
            return null;
        }

        return ['sourceMTime' => (int) $decoded['sourceMTime'], 'icons' => $decoded['icons']];
    }

    /**
     * @param array<int, array{name: string, label: string, category: string, keywords: array<int, string>, style: string}> $icons
     */
    private function writeIconCache(string $path, int $sourceMTime, array $icons): void
    {
        $encoded = json_encode(['sourceMTime' => $sourceMTime, 'icons' => $icons]);

        if ($encoded === false) {
            return;
        }

        $dir = dirname($path);
        // Write-then-rename so a concurrent reader never sees a half-written file — rename() is atomic.
        $tmpPath = $path . '.tmp-' . uniqid('', true);

        // The cache is optional: on read-only storage the index is simply rebuilt on the next request.
        QuietCall::run(static function () use ($dir, $tmpPath, $path, $encoded): void {
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }

            if (file_put_contents($tmpPath, $encoded) !== false) {
                rename($tmpPath, $path);
            }
        });
    }

    /**
     * @return array{enabled: bool, delivery: string, version: string, self_hosted_url: string, compatibility_mode: bool}
     */
    public function settings(): array
    {
        if ($this->settingsCache !== null) {
            return $this->settingsCache;
        }

        $stored = ActiveConfig::instance()->option(self::OPTION_KEY, null);
        $decoded = is_string($stored) ? json_decode($stored, true) : null;

        $defaults = [
            'enabled' => false,
            'delivery' => 'cdn',
            'version' => self::DEFAULT_VERSION,
            'self_hosted_url' => '',
            'compatibility_mode' => false,
        ];

        $settings = array_merge($defaults, is_array($decoded) ? $decoded : []);

        $settings = [
            'enabled' => (bool) $settings['enabled'],
            'delivery' => $settings['delivery'] === 'self_hosted' ? 'self_hosted' : 'cdn',
            'version' => trim((string) $settings['version']) !== '' ? trim((string) $settings['version']) : self::DEFAULT_VERSION,
            'self_hosted_url' => trim((string) $settings['self_hosted_url']),
            'compatibility_mode' => (bool) $settings['compatibility_mode'],
        ];

        $this->settingsCache = $settings;

        return $settings;
    }

    /**
     * @param array{enabled: bool, delivery: string, version: string, self_hosted_url: string, compatibility_mode: bool} $settings
     */
    public function saveSettings(array $settings): void
    {
        ActiveConfig::instance()->setOption(self::OPTION_KEY, json_encode($settings));
        $this->settingsCache = null;
    }

    public function isEnabled(): bool
    {
        return $this->settings()['enabled'];
    }

    public function markUsed(): void
    {
        $this->used = true;
    }

    public function isUsed(): bool
    {
        return $this->used;
    }

    /**
     * The CSS URL(s) for the current settings, plus a v4-shims stylesheet
     * when Compatibility Mode restores old `fa fa-camera`-style class names.
     *
     * @return array<int, string>
     */
    public function cssUrls(): array
    {
        $settings = $this->settings();

        if ($settings['delivery'] === 'self_hosted') {
            if ($settings['self_hosted_url'] === '') {
                return [];
            }

            $urls = [$settings['self_hosted_url']];

            if ($settings['compatibility_mode']) {
                $shim = preg_replace('/\/all(\.min)?\.css$/', '/v4-shims$1.css', $settings['self_hosted_url']);
                $urls[] = $shim ?? $settings['self_hosted_url'];
            }

            return $urls;
        }

        $version = $settings['version'];
        $urls = ["https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@{$version}/css/all.min.css"];

        if ($settings['compatibility_mode']) {
            $urls[] = "https://cdn.jsdelivr.net/npm/@fortawesome/fontawesome-free@{$version}/css/v4-shims.min.css";
        }

        return $urls;
    }

    /**
     * Echoes one `<link rel="stylesheet">` per cssUrls() entry, hooked to
     * 'head_assets' (fired just before `</head>`).
     *
     * Gated on isEnabled() only, not isUsed(): the header renders before the
     * body, so by the time an `[icon]`/lp_icon() call runs, `</head>` is
     * already emitted — gating on isUsed() would silently drop the stylesheet.
     */
    public function printHeadLinks(): void
    {
        if (!$this->isEnabled()) {
            return;
        }

        foreach ($this->cssUrls() as $url) {
            echo '<link rel="stylesheet" href="' . esc_url($url) . '">' . "\n";
        }
    }

    /**
     * Adds the configured self-hosted origin to style-src/font-src so the
     * browser doesn't drop it under the default same-origin-only CSP.
     * No-op for CDN delivery, already allow-listed in bootstrap.php.
     *
     * @param array<string, string> $directives
     * @return array<string, string>
     */
    public function filterCsp(array $directives): array
    {
        $settings = $this->settings();

        if ($settings['delivery'] !== 'self_hosted' || $settings['self_hosted_url'] === '') {
            return $directives;
        }

        $scheme = parse_url($settings['self_hosted_url'], PHP_URL_SCHEME);
        $host = parse_url($settings['self_hosted_url'], PHP_URL_HOST);

        if (!is_string($scheme) || !is_string($host) || $host === '') {
            return $directives;
        }

        $origin = $scheme . '://' . $host;

        if (isset($directives['style-src'])) {
            $directives['style-src'] .= ' ' . $origin;
        }

        if (isset($directives['font-src'])) {
            $directives['font-src'] .= ' ' . $origin;
        }

        return $directives;
    }

    /**
     * Builds one icon's `<i>` markup. $args accepts: style (solid/regular/
     * brands/light/thin/duotone, default solid), size (fa-xs..fa-10x),
     * rotate (90/180/270), flip (horizontal/vertical/both), animation
     * (spin/pulse/beat/...), color (hex or CSS color keyword, rendered as
     * a dynamic per-call inline style), class (extra space-separated
     * classes), and label (accessible name — when given, the icon gets
     * role="img" aria-label="..."; when omitted, it's marked
     * aria-hidden="true" as purely decorative).
     *
     * @param array<string, mixed> $args
     */
    public function icon(string $name, array $args = []): string
    {
        $name = trim($name);

        if ($name === '') {
            return '';
        }

        $style = isset($args['style']) && is_string($args['style']) && isset(self::ALLOWED_STYLES[$args['style']])
            ? self::ALLOWED_STYLES[$args['style']]
            : 'fa-solid';

        $classes = [$style, 'fa-' . $this->sanitizeSlug($name)];

        if (isset($args['size']) && is_string($args['size']) && in_array($args['size'], self::ALLOWED_SIZES, true)) {
            $classes[] = 'fa-' . $args['size'];
        }

        if (isset($args['rotate']) && in_array((string) $args['rotate'], self::ALLOWED_ROTATIONS, true)) {
            $classes[] = 'fa-rotate-' . (string) $args['rotate'];
        }

        if (isset($args['flip']) && is_string($args['flip']) && in_array($args['flip'], self::ALLOWED_FLIPS, true)) {
            $classes[] = 'fa-flip-' . $args['flip'];
        }

        if (isset($args['animation']) && is_string($args['animation']) && in_array($args['animation'], self::ALLOWED_ANIMATIONS, true)) {
            $classes[] = 'fa-' . $args['animation'];
        }

        if (isset($args['class']) && is_string($args['class']) && trim($args['class']) !== '') {
            $extra = trim((string) preg_replace('/[^a-zA-Z0-9_\- ]/', '', $args['class']));

            if ($extra !== '') {
                $classes[] = $extra;
            }
        }

        $styleAttr = '';

        if (isset($args['color']) && is_string($args['color']) && $this->isSafeColor($args['color'])) {
            $styleAttr = ' style="color:' . esc_attr(trim($args['color'])) . '"';
        }

        $label = isset($args['label']) && is_string($args['label']) ? trim($args['label']) : '';
        $ariaAttr = $label !== '' ? ' role="img" aria-label="' . esc_attr($label) . '"' : ' aria-hidden="true"';

        $this->markUsed();

        return '<i class="' . esc_attr(implode(' ', $classes)) . '"' . $ariaAttr . $styleAttr . '></i>';
    }

    /**
     * Replaces every `[icon name="..."]` in already-sanitized HTML with
     * icon() markup. Not run when disabled — an unrendered `[icon ...]`
     * literal signals more clearly than a styleless icon box would.
     */
    public function renderShortcodes(string $html): string
    {
        if (!$this->isEnabled()) {
            return $html;
        }

        $result = preg_replace_callback(self::SHORTCODE_PATTERN, function (array $matches): string {
            $attributes = $this->parseShortcodeAttributes($matches[1]);
            $name = isset($attributes['name']) ? $attributes['name'] : '';

            if ($name === '') {
                return $matches[0];
            }

            unset($attributes['name']);

            return $this->icon($name, $attributes);
        }, $html);

        return $result ?? $html;
    }

    /**
     * @return array<string, string>
     */
    private function parseShortcodeAttributes(string $raw): array
    {
        $attributes = [];

        preg_match_all(
            '/([a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*"([^"]*)"|([a-zA-Z_][a-zA-Z0-9_]*)\s*=\s*\'([^\']*)\'/',
            $raw,
            $matches,
            PREG_SET_ORDER,
        );

        foreach ($matches as $match) {
            if ($match[1] !== '') {
                $attributes[strtolower($match[1])] = $match[2];
            } else {
                $attributes[strtolower($match[3])] = $match[4];
            }
        }

        return $attributes;
    }

    private function sanitizeSlug(string $name): string
    {
        $slug = strtolower((string) preg_replace('/[^a-zA-Z0-9\-]+/', '-', $name));

        return trim($slug, '-');
    }

    private function isSafeColor(string $color): bool
    {
        return preg_match('/^#[0-9a-fA-F]{3,8}$|^[a-zA-Z]{3,20}$/', trim($color)) === 1;
    }
}
