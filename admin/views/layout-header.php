<?php

/**
 * The shared admin page chrome: the top nav, sidebar menu, and page header, included at the top of every admin view.
 *
 * @package LumoraPress
 * @subpackage Admin
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */
/** @var \LumoraPress\Core\Kernel $kernel */
/** @var array<string, array{label: string, icon: string, capability: string|null, default_child?: string, children?: array<string, array{label: string, icon: string, capability: string|null, group?: string}>}> $menu */
/** @var string $page */
/** @var string|null $subpage */
/** @var array{label: string, capability: string|null} $activeEntry */
/** @var array<int, array{label: string, url: string|null}> $breadcrumbs */
/** @var \LumoraPress\Models\User $currentUser */

use LumoraPress\Core\Security\Csrf;
use LumoraPress\Models\SidebarMode;
use LumoraPress\Models\ThemePreference;

if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}

$version = require LUMORA_ROOT . '/version.php';

// Rendered server-side before the stylesheet is requested, so there's no
// flash-of-wrong-theme. Auto (the default) omits the attribute entirely,
// leaving admin.css's prefers-color-scheme query as the sole source of truth.
$themeAttribute = match ($currentUser->themePreference) {
    ThemePreference::Light => ' data-theme="light"',
    ThemePreference::Dark => ' data-theme="dark"',
    ThemePreference::Auto => '',
};

// The quick toggle only switches between Light and Dark, never Auto —
// starting from Auto it commits to Dark first. Returning to "follow the
// system" is a deliberate choice made on the Profile page instead.
$isDarkPreference = $currentUser->themePreference === ThemePreference::Dark;
$nextThemePreference = $isDarkPreference ? ThemePreference::Light : ThemePreference::Dark;
$themeToggleLabel = $isDarkPreference ? 'Switch to light mode' : 'Switch to dark mode';

// Rendered on <html> for the same no-flash reason as the color scheme. A null
// mode means the account never chose, so sidebar-mode.js falls back to the
// per-browser value; once saved, the account always wins.
$sidebarExpanded = $currentUser->sidebarMode === SidebarMode::Expanded;
$sidebarHtmlAttributes = ($sidebarExpanded ? ' class="lp-admin-sidebar-expanded"' : '')
    . ($currentUser->sidebarMode !== null ? ' data-lp-sidebar-saved="1"' : '');
$sidebarToggleLabel = $sidebarExpanded ? 'Collapse sidebar' : 'Expand sidebar';
$sidebarToggleGlyph = $sidebarExpanded ? '&laquo;' : '&raquo;';
$sidebarModeToken = Csrf::token('sidebar_mode_toggle');

// Condensed sidebar counterparts of dashboard.php's own full-text alerts (LP-177) — same
// visibility rules, so a screen other than Dashboard still surfaces them instead of only
// showing on the one screen an admin might not be looking at.
$sidebarInstallDirectoryExists = is_dir(LUMORA_ROOT . '/install');
$sidebarMaintenanceActive = $currentUser->can('manage_options') && $kernel->maintenance->isActive();

/**
 * A plugin-contributed condensed sidebar alert, in the same spot as the two core checks
 * above but without a core code change per plugin — see docs/DEVELOPER-APIS.md. Each entry:
 * ['variant' => 'error'|'warning', 'url' => string, 'title' => string, 'label' => string
 * (trusted HTML, not escaped — matches dashboard_widgets' own trusted-output convention)].
 *
 * @var array<int, array{variant: string, url: string, title: string, label: string}> $sidebarPluginAlerts
 */
$sidebarPluginAlerts = apply_filters('admin_sidebar_alerts', [], $currentUser);
?>
<!DOCTYPE html>
<html lang="en"<?= $themeAttribute ?><?= $sidebarHtmlAttributes ?>>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= esc_html($activeEntry['label']) ?> &lsaquo; Lumora Press</title>
    <link rel="stylesheet" href="<?= esc_url(admin_asset_url('css/admin.css')) ?>">
    <?php if ($currentUser->sidebarMode === null): ?>
        <script src="<?= esc_url(admin_asset_url('js/sidebar-init.js')) ?>"></script>
    <?php endif; ?>
</head>
<body class="lp-admin">
<a class="lp-skip-link" href="#lp-admin-content">Skip to content</a>
<div class="lp-admin__shell">
    <aside class="lp-admin__sidebar" id="lp-admin-mobile-sidebar">
        <div class="lp-admin__brand">
            <span class="lp-admin__brand-label">Lumora Press</span>
            <span class="lp-admin__version"><?= esc_html((string) $version['version']) ?></span>
        </div>
        <?php if ($sidebarInstallDirectoryExists): ?>
            <a class="lp-alert lp-alert--error lp-admin__sidebar-alert" href="<?= esc_url(admin_url('dashboard')) ?>" title="The install/ directory still exists on the server and should be removed for security. See the Dashboard for details.">
                <code>install/</code> directory still present &mdash; remove it
            </a>
        <?php endif; ?>
        <?php if ($sidebarMaintenanceActive): ?>
            <a class="lp-alert lp-alert--warning lp-admin__sidebar-alert" href="<?= esc_url(admin_url('maintenance/maintenance-mode')) ?>" title="Visitors currently see the maintenance page instead of the site. Turn it off from Maintenance &rsaquo; Maintenance Mode or the Dashboard.">
                Maintenance mode is <strong>ON</strong>
            </a>
        <?php endif; ?>
        <?php foreach ($sidebarPluginAlerts as $sidebarPluginAlert): ?>
            <a class="lp-alert lp-alert--<?= esc_attr($sidebarPluginAlert['variant']) ?> lp-admin__sidebar-alert" href="<?= esc_url($sidebarPluginAlert['url']) ?>" title="<?= esc_attr($sidebarPluginAlert['title']) ?>">
                <?= $sidebarPluginAlert['label'] ?>
            </a>
        <?php endforeach; ?>
        <?php /* LP-154: same shared control row as the one right above .lp-admin__user below — see that one's comment. */ ?>
        <div class="lp-admin__sidebar-controls">
            <button type="button" class="lp-admin__nav-toggle-all" data-lp-nav-toggle-all aria-label="Expand all menu sections">&#8862;</button>
            <button type="button" class="lp-admin__sidebar-mode-toggle" data-lp-sidebar-mode-toggle data-lp-sidebar-mode-url="<?= esc_url(admin_url('dashboard')) ?>" data-lp-sidebar-mode-token="<?= esc_attr($sidebarModeToken) ?>" aria-pressed="<?= $sidebarExpanded ? 'true' : 'false' ?>" aria-label="<?= esc_attr($sidebarToggleLabel) ?>"><?= $sidebarToggleGlyph ?></button>
        </div>
        <div class="lp-admin__site-link">
            <a href="<?= esc_url(site_url()) ?>" target="_blank" rel="noopener">&larr; View Site</a>
        </div>
        <nav class="lp-admin__nav" aria-label="Admin menu">
            <ul>
                <?php
                // A hidden tab page highlights the entry that owns it.
                $effectiveSub = $activeEntry['tab_parent'] ?? $subpage;
                $effectiveRoute = $effectiveSub !== null ? "{$page}/{$effectiveSub}" : $page;
                $canSee = static fn (array $entry): bool => $entry['capability'] === null || $currentUser->can($entry['capability']);
                $childUrl = static fn (string $parentSlug, string $childSlug, array $child): string => admin_url($child['route'] ?? "{$parentSlug}/{$childSlug}");
                ?>
                <?php foreach ($menu as $slug => $item): ?>
                    <?php if (!empty($item['hidden']) || !$canSee($item)) {
                        continue;
                    } ?>
                    <?php
                    $isParentActive = $slug === $page;
                    $parentHref = null;
                    $firstVisibleHref = null;

                    foreach ($item['children'] ?? [] as $childSlug => $child) {
                        if (isset($child['route']) && strtok($child['route'], '/') === $page) {
                            $isParentActive = true;
                        }

                        if ($firstVisibleHref === null && empty($child['hidden']) && $canSee($child)) {
                            $firstVisibleHref = $childUrl($slug, $childSlug, $child);
                        }

                        if ($childSlug === ($item['default_child'] ?? null) && $canSee($child)) {
                            $parentHref = $childUrl($slug, $childSlug, $child);
                        }
                    }

                    $parentHref ??= $firstVisibleHref;

                    if (isset($item['children']) && $parentHref === null) {
                        continue;
                    }
                    ?>
                    <?php if (isset($item['children'])): ?>
                        <li class="lp-admin__nav-item lp-admin__nav-item--parent<?= $isParentActive ? ' is-active is-open' : '' ?>" data-menu-slug="<?= esc_attr($slug) ?>">
                            <span class="lp-admin__nav-parent-row">
                                <a href="<?= esc_url((string) $parentHref) ?>" title="<?= esc_attr($item['label']) ?>"><span class="lp-admin__nav-icon" aria-hidden="true"><?= esc_html($item['icon']) ?></span><span class="lp-admin__nav-label"><?= esc_html($item['label']) ?></span></a>
                                <button
                                    type="button"
                                    class="lp-admin__nav-toggle"
                                    aria-expanded="<?= $isParentActive ? 'true' : 'false' ?>"
                                    aria-controls="lp-admin-submenu-<?= esc_attr($slug) ?>"
                                >
                                    <span class="lp-admin__nav-toggle-icon" aria-hidden="true"></span>
                                    <span class="lp-visually-hidden"><?= esc_html($item['label']) ?> submenu</span>
                                </button>
                            </span>
                            <ul class="lp-admin__nav-submenu" id="lp-admin-submenu-<?= esc_attr($slug) ?>">
                                <?php $currentGroup = null; ?>
                                <?php foreach ($item['children'] as $childSlug => $child): ?>
                                    <?php if (!empty($child['hidden']) || !$canSee($child)) {
                                        continue;
                                    } ?>
                                    <?php if (isset($child['group']) && $child['group'] !== $currentGroup): ?>
                                        <?php $currentGroup = $child['group']; ?>
                                        <li class="lp-admin__nav-group-label"><?= esc_html($currentGroup) ?></li>
                                    <?php endif; ?>
                                    <?php $childActive = isset($child['route']) ? $child['route'] === $effectiveRoute : ($slug === $page && $childSlug === $effectiveSub); ?>
                                    <li class="lp-admin__nav-item<?= $childActive ? ' is-active' : '' ?>">
                                        <a href="<?= esc_url($childUrl($slug, $childSlug, $child)) ?>"><span class="lp-admin__nav-icon" aria-hidden="true"><?= esc_html($child['icon']) ?></span><?= esc_html($child['label']) ?></a>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </li>
                    <?php else: ?>
                        <li class="lp-admin__nav-item<?= $isParentActive ? ' is-active' : '' ?>">
                            <a href="<?= esc_url(admin_url($slug)) ?>" title="<?= esc_attr($item['label']) ?>"><span class="lp-admin__nav-icon" aria-hidden="true"><?= esc_html($item['icon']) ?></span><span class="lp-admin__nav-label"><?= esc_html($item['label']) ?></span><?php if (($item['count'] ?? 0) > 0): ?><span class="lp-admin__nav-count"><?= (int) $item['count'] ?><span class="lp-admin__nav-alert" aria-hidden="true">!</span><span class="lp-visually-hidden"> unread</span></span><?php endif; ?></a>
                        </li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </nav>
        <?php /* LP-151/LP-154: one shared row for LP-092's expand/collapse-all toggle (hidden in collapsed-sidebar mode; only makes sense in the expanded layout) and the sidebar-mode switch between collapsed/icon and classic full-width (always visible in both modes) — see admin.css's `.lp-admin__sidebar-controls`/`html:not(.lp-admin-sidebar-expanded)` rules and admin/assets/js/sidebar-mode.js. */ ?>
        <div class="lp-admin__sidebar-controls">
            <button type="button" class="lp-admin__nav-toggle-all" data-lp-nav-toggle-all aria-label="Expand all menu sections">&#8862;</button>
            <button type="button" class="lp-admin__sidebar-mode-toggle" data-lp-sidebar-mode-toggle data-lp-sidebar-mode-url="<?= esc_url(admin_url('dashboard')) ?>" data-lp-sidebar-mode-token="<?= esc_attr($sidebarModeToken) ?>" aria-pressed="<?= $sidebarExpanded ? 'true' : 'false' ?>" aria-label="<?= esc_attr($sidebarToggleLabel) ?>"><?= $sidebarToggleGlyph ?></button>
        </div>
        <div class="lp-admin__user">
            <div class="lp-admin__user-row">
                <span class="lp-admin__user-name"><?= esc_html($currentUser->displayName) ?></span>
                <form method="post" action="" class="lp-admin__theme-toggle-form">
                    <?= Csrf::field('quick_theme_toggle') ?>
                    <input type="hidden" name="form" value="quick_theme_toggle">
                    <input type="hidden" name="theme_preference" value="<?= esc_attr($nextThemePreference->value) ?>">
                    <button type="submit" class="lp-admin__theme-toggle" title="<?= esc_attr($themeToggleLabel) ?>" aria-label="<?= esc_attr($themeToggleLabel) ?>">
                        <?= $isDarkPreference ? '☀️' : '🌙' ?>
                    </button>
                </form>
            </div>
            <a class="lp-admin__logout" href="<?= esc_url(admin_url('logout')) ?>">Log Out</a>
        </div>
    </aside>
    <?php /* Dismissible backdrop behind the mobile off-canvas sidebar drawer; hidden entirely above the 782px breakpoint (see admin.css), and above it via display:none regardless of state. */ ?>
    <div class="lp-admin__sidebar-backdrop" data-lp-mobile-nav-backdrop></div>
    <main id="lp-admin-content" class="lp-admin__content">
        <?php /* Hamburger toggle for the mobile off-canvas sidebar; hidden entirely above the 782px breakpoint via admin.css, not just visually collapsed, so it's never in the desktop tab order. */ ?>
        <button
            type="button"
            class="lp-admin__mobile-nav-toggle"
            data-lp-mobile-nav-toggle
            aria-expanded="false"
            aria-controls="lp-admin-mobile-sidebar"
        >
            <span aria-hidden="true">&#9776;</span> Menu
        </button>
        <?php
        // The index is embedded rather than fetched so live filtering needs no extra endpoint; it already holds
        // only screens this user can open, so the filter can never suggest one that would answer 403.
        $adminSearchIndex = array_map(
            static fn (array $entry): array => [
                'label' => $entry['label'],
                'parent' => $entry['parent'],
                'group' => $entry['group'],
                'url' => admin_url($entry['route']),
                'keywords' => $entry['keywords'],
            ],
            $adminSearch->accessibleEntries(static fn (?string $capability): bool => $currentUser->can((string) $capability)),
        );
        // The HEX flags keep any label from closing the script element it is embedded in.
        /** @psalm-taint-escape has_quotes */
        $adminSearchJson = json_encode($adminSearchIndex, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $adminSearchQuery = $page === 'admin-search' && is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
        ?>
        <form class="lp-admin__search" role="search" method="get" action="<?= esc_url(admin_url('admin-search')) ?>" data-lp-admin-search>
            <label class="lp-visually-hidden" for="lp-admin-search-input">Search the admin</label>
            <input type="search" id="lp-admin-search-input" class="lp-admin__search-input" name="q" value="<?= esc_attr($adminSearchQuery) ?>" placeholder="Search the admin (press /)" autocomplete="off" role="combobox" aria-autocomplete="list" aria-expanded="false" aria-controls="lp-admin-search-suggestions" data-lp-admin-search-input>
            <button type="submit" class="lp-button lp-admin__search-submit">Search</button>
            <ul class="lp-admin__search-suggestions" id="lp-admin-search-suggestions" role="listbox" aria-label="Matching admin screens" hidden></ul>
            <script type="application/json" data-lp-admin-search-index><?= $adminSearchJson ?></script>
        </form>
        <?php if ($kernel->recoverySession->isActive()): ?>
            <div class="lp-alert lp-alert--warning lp-recovery-banner" role="status">
                <p>
                    <strong>Recovery mode is on.</strong> Failing plugins and themes are paused for you only.
                    Fix them on the <a href="<?= esc_url(admin_url('plugins')) ?>">Plugins</a> or <a href="<?= esc_url(admin_url('appearance/themes')) ?>">Themes</a> screen.
                </p>
                <form method="post" action="<?= esc_url(admin_url('dashboard')) ?>" class="lp-admin__inline-form">
                    <?= \LumoraPress\Core\Security\Csrf::field('exit_recovery_mode') ?>
                    <input type="hidden" name="form" value="exit_recovery_mode">
                    <button type="submit" class="lp-button lp-button--secondary">Exit Recovery Mode</button>
                </form>
            </div>
        <?php endif; ?>
        <?php if (count($breadcrumbs) > 1): ?>
            <nav class="lp-admin__breadcrumbs" aria-label="Breadcrumb">
                <ol>
                    <?php foreach ($breadcrumbs as $index => $crumb): ?>
                        <li>
                            <?php if ($crumb['url'] !== null && $index !== array_key_last($breadcrumbs)): ?>
                                <a href="<?= esc_url($crumb['url']) ?>"><?= esc_html($crumb['label']) ?></a>
                            <?php else: ?>
                                <span aria-current="page"><?= esc_html($crumb['label']) ?></span>
                            <?php endif; ?>
                        </li>
                    <?php endforeach; ?>
                </ol>
            </nav>
        <?php endif; ?>
        <?php
        // Sibling pages that are really one task are joined by a strip of links, since each runs its own stepped or posted flow.
        $tabOwnerSlug = $activeEntry['tab_parent'] ?? ($subpage ?? null);
        $tabStrip = $tabOwnerSlug !== null ? ($menu[$page]['children'][$tabOwnerSlug]['tabs'] ?? null) : null;
        ?>
        <?php if (is_array($tabStrip)): ?>
            <nav class="lp-admin__tabstrip" aria-label="Section pages">
                <?php foreach ($tabStrip as $tabSlug => $tabLabel): ?>
                    <a class="lp-admin__tabstrip-link" href="<?= esc_url(admin_url("{$page}/{$tabSlug}")) ?>"<?= $tabSlug === $subpage ? ' aria-current="page"' : '' ?>><?= esc_html($tabLabel) ?></a>
                <?php endforeach; ?>
            </nav>
        <?php endif; ?>
