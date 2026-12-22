<?php

/**
 * Finds admin screens by name, for the search box in the admin header.
 *
 * @package LumoraPress
 * @subpackage Services
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.7.0
 */

declare(strict_types=1);

namespace LumoraPress\Services;

/**
 * The index is derived from the admin menu array itself, so a screen added to the menu is
 * searchable without a second list to keep in step. Keywords only add words an administrator
 * might type that the label doesn't contain.
 *
 * @phpstan-type SearchEntry array{label: string, parent: string, group: string, route: string, capability: string|null, keywords: string}
 */
final class AdminSearchService
{
    /** Words people type for a screen whose label doesn't contain them. */
    private const KEYWORDS = [
        'settings/general' => 'site title tagline timezone time zone date format language admin email',
        'settings/reading' => 'homepage front page posts per page feed rss excerpt',
        'settings/writing' => 'editor default category markdown wysiwyg emoji',
        'settings/media' => 'image sizes thumbnails uploads upload limit',
        'settings/embeds' => 'oembed youtube video iframe',
        'settings/permalinks' => 'url structure slug links',
        'settings/redirects' => '301 302 moved forward',
        'settings/search' => 'site search index results',
        'settings/discussion' => 'comments moderation spam akismet avatars',
        'settings/registration' => 'sign up signup new users register',
        'settings/privacy' => 'gdpr cookies ip address data export erase',
        'settings/security' => 'password login throttle csp headers two factor shield',
        'settings/performance' => 'cache speed compression litespeed',
        'posts/all-posts' => 'articles blog entries edit trash',
        'posts/new' => 'write publish article add create',
        'posts/shortcodes' => 'shortcode reference embed',
        'pages/new' => 'add create static',
        'media/media' => 'library images files attachments',
        'media/thumbnails' => 'regenerate resize',
        'comments' => 'moderate approve spam reply',
        'appearance/themes' => 'activate install design',
        'appearance/customize' => 'theme options colors fonts logo header',
        'appearance/widgets' => 'sidebar footer areas',
        'appearance/menus' => 'navigation nav links',
        'appearance/custom-css' => 'stylesheet code style',
        'appearance/editor' => 'theme files php css edit',
        'plugins/installed' => 'activate deactivate extensions add-ons delete',
        'maintenance/updates' => 'upgrade version backup github release',
        'maintenance/import' => 'wordpress migrate xml',
        'maintenance/tools' => 'cleanup dummy content sweep',
        'maintenance/maintenance-mode' => 'offline coming soon down',
        'maintenance/system-information' => 'php version server debug diagnostics',
        'maintenance/logs' => 'errors audit history',
        'users/all-users' => 'accounts roles people members',
        'users/profile' => 'password display name avatar color scheme dark mode account',
        'notifications' => 'alerts inbox messages',
    ];

    /**
     * @param array<string, array<string, mixed>> $menu The admin menu array as admin/index.php builds it.
     * @param array<int, mixed> $extraEntries Entries contributed by plugins (see the admin_search_entries filter).
     */
    public function __construct(
        private readonly array $menu,
        private readonly array $extraEntries = [],
    ) {
    }

    /**
     * Every screen in the index, one per route, in menu order.
     *
     * Children of a hidden top-level entry are still indexed: some real screens (a plugin's Settings tab)
     * live there. The first entry for a route wins, so a screen that is also in a sidebar section keeps
     * that section's name.
     *
     * @return list<SearchEntry>
     */
    public function entries(): array
    {
        $entries = [];

        foreach ($this->menu as $slug => $item) {
            if (isset($item['children']) && is_array($item['children'])) {
                foreach ($item['children'] as $childSlug => $child) {
                    $route = (string) ($child['route'] ?? "{$slug}/{$childSlug}");
                    $this->add($entries, [
                        'label' => (string) $child['label'],
                        'parent' => (string) $item['label'],
                        'group' => (string) ($child['group'] ?? ''),
                        'route' => $route,
                        'capability' => $child['capability'] ?? null,
                        'keywords' => self::KEYWORDS[$route] ?? '',
                    ]);
                }

                continue;
            }

            // A hidden flat entry has no screen of its own to find (the search results page is one).
            if (!empty($item['hidden'])) {
                continue;
            }

            $this->add($entries, [
                'label' => (string) $item['label'],
                'parent' => '',
                'group' => '',
                'route' => (string) $slug,
                'capability' => $item['capability'] ?? null,
                'keywords' => self::KEYWORDS[$slug] ?? '',
            ]);
        }

        foreach ($this->extraEntries as $extra) {
            if (!is_array($extra) || !is_string($extra['label'] ?? null) || !is_string($extra['route'] ?? null)) {
                continue;
            }

            $this->add($entries, [
                'label' => $extra['label'],
                'parent' => is_string($extra['parent'] ?? null) ? $extra['parent'] : '',
                'group' => '',
                'route' => $extra['route'],
                'capability' => is_string($extra['capability'] ?? null) ? $extra['capability'] : null,
                'keywords' => is_string($extra['keywords'] ?? null) ? $extra['keywords'] : '',
            ]);
        }

        return $entries;
    }

    /**
     * The entries a user may open, so the browser-side filter never offers a screen that would answer 403.
     *
     * @param callable(string|null): bool $canAccess
     * @return list<SearchEntry>
     */
    public function accessibleEntries(callable $canAccess): array
    {
        return array_values(array_filter(
            $this->entries(),
            static fn (array $entry): bool => $entry['capability'] === null || $canAccess($entry['capability']),
        ));
    }

    /**
     * Entries matching every word of the query, best match first.
     *
     * @param callable(string|null): bool $canAccess
     * @return list<SearchEntry>
     */
    public function search(string $query, callable $canAccess, int $limit = 30): array
    {
        $words = preg_split('/\s+/', self::fold($query), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($words === []) {
            return [];
        }

        $scored = [];

        foreach ($this->accessibleEntries($canAccess) as $position => $entry) {
            $score = self::score($entry, $words);

            if ($score > 0) {
                $scored[] = ['score' => $score, 'position' => $position, 'entry' => $entry];
            }
        }

        // Menu order breaks ties so equally good matches stay in the order the sidebar shows them.
        usort($scored, static fn (array $a, array $b): int => [$b['score'], $a['position']] <=> [$a['score'], $b['position']]);

        return array_map(static fn (array $row): array => $row['entry'], array_slice($scored, 0, max(1, $limit)));
    }

    /**
     * @param list<SearchEntry> $entries
     * @param SearchEntry $entry
     */
    private function add(array &$entries, array $entry): void
    {
        $route = trim($entry['route'], '/');

        if ($route === '' || $entry['label'] === '') {
            return;
        }

        foreach ($entries as $existing) {
            if ($existing['route'] === $route) {
                return;
            }
        }

        $entry['route'] = $route;
        $entries[] = $entry;
    }

    /**
     * Zero when any word is missing, so every word has to match somewhere.
     *
     * @param SearchEntry $entry
     * @param list<string> $words
     */
    private static function score(array $entry, array $words): int
    {
        $label = self::fold($entry['label']);
        $context = self::fold($entry['parent'] . ' ' . $entry['group']);
        $keywords = self::fold($entry['keywords']);
        $total = 0;

        foreach ($words as $word) {
            $wordScore = match (true) {
                $label === $word => 100,
                str_starts_with($label, $word) => 80,
                str_contains(' ' . $label, ' ' . $word) => 60,
                str_contains($label, $word) => 40,
                str_contains(' ' . $context, ' ' . $word) => 20,
                str_contains(' ' . $keywords, ' ' . $word) => 10,
                str_contains($context . ' ' . $keywords, $word) => 5,
                default => 0,
            };

            if ($wordScore === 0) {
                return 0;
            }

            $total += $wordScore;
        }

        return $total;
    }

    private static function fold(string $text): string
    {
        return mb_strtolower(trim($text));
    }
}
