<?php

/**
 * The results page for the admin search box: screens matching the typed words, grouped by menu section.
 *
 * @package LumoraPress
 * @subpackage Admin
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.7.0
 */
/** @var \LumoraPress\Core\Kernel $kernel */
/** @var \LumoraPress\Models\User $currentUser */
/** @var \LumoraPress\Services\AdminSearchService $adminSearch */

if (!isset($kernel)) {
    http_response_code(403);
    exit('Direct access is not permitted.');
}

$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$results = $query === ''
    ? []
    : $adminSearch->search($query, static fn (?string $capability): bool => $currentUser->can((string) $capability), 100);

// Entries without a menu section (the Dashboard, Comments) share one group so nothing is left out.
$grouped = [];

foreach ($results as $result) {
    $grouped[$result['parent'] !== '' ? $result['parent'] : 'General'][] = $result;
}
?>
<h1 class="lp-admin__title">Search the Admin</h1>

<section class="lp-admin__panel">
    <h2><?= $query === '' ? 'Results' : esc_html(sprintf('%d %s for "%s"', count($results), count($results) === 1 ? 'screen' : 'screens', $query)) ?></h2>

    <?php if ($query === ''): ?>
        <p class="lp-field__hint">Type a screen or setting name, such as <em>permalinks</em>, <em>comments</em> or <em>dark mode</em>, in the box above.</p>
    <?php elseif ($results === []): ?>
        <p>Nothing in the admin matches that. This searches screens and settings pages; to find a post or page, use the search on Posts &rsaquo; All Posts or Pages &rsaquo; All Pages.</p>
    <?php else: ?>
        <?php foreach ($grouped as $groupLabel => $groupResults): ?>
            <h3 class="lp-admin__search-group"><?= esc_html((string) $groupLabel) ?></h3>
            <ul class="lp-admin__search-results">
                <?php foreach ($groupResults as $result): ?>
                    <li class="lp-admin__search-result">
                        <a href="<?= esc_url(admin_url($result['route'])) ?>"><?= esc_html($result['label']) ?></a>
                        <?php if ($result['group'] !== ''): ?>
                            <span class="lp-admin__search-result-context"><?= esc_html($result['group']) ?></span>
                        <?php endif; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
