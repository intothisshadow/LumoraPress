<?php

/**
 * Category CRUD, slug generation, hierarchy, and the many-to-many relationship with posts.
 *
 * @package LumoraPress
 * @subpackage Services
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Services;

use DateTimeImmutable;
use LumoraPress\Core\Database\Database;
use LumoraPress\Core\Hooks\HookManager;
use LumoraPress\Models\Category;
use RuntimeException;

/**
 * Category CRUD, slug generation, hierarchy, and the post relationship via
 * {prefix}post_categories. Categories have no author/ownership concept — any user with
 * edit_posts can edit any category, and delete_posts is required to delete one.
 *
 * Every query uses a distinct placeholder name per occurrence, even for a repeated value:
 * MySQL's native prepare protocol (emulated prepares are disabled) throws
 * "SQLSTATE[HY093]" if a named placeholder repeats within one query.
 */
final class CategoryService
{
    /**
     * Mirrors PostService::MAX_TITLE_LENGTH/PageService::MAX_TITLE_LENGTH — matches the
     * categories table's own `name VARCHAR(191)` column.
     */
    public const MAX_NAME_LENGTH = 191;

    /**
     * Request-scoped findById() memoization. A single request routinely resolves the same
     * category id many times over — ancestors() walking a shared prefix for several sibling
     * URLs, sitemap.xml generation looping every category, an archive page's post listing
     * repeating the same category badge — so this collapses those into one query per id.
     * Holds null for a confirmed miss too, so a repeated lookup for a nonexistent id doesn't
     * keep re-querying. Cleared by any method that can change a category's stored fields.
     *
     * @var array<int, Category|null>
     */
    private array $byIdCache = [];

    /**
     * How many distinct ids findById() has had to query for this request. A second one means
     * the caller is walking many categories (a sidebar widget building a URL per category),
     * so the whole table is loaded once instead of one query per id.
     */
    private int $byIdMisses = 0;

    /** True once byIdCache holds every row, so an id missing from it is known not to exist. */
    private bool $byIdComplete = false;

    /**
     * Request-scoped memoization of listAllForTree()'s result, mirroring
     * PageService::$treeCache exactly — the admin Categories tree view, the Menus screen's
     * "Add Categories" panel, and the Post editor's category picker all build from the same
     * tree within one request.
     *
     * @var array<int, array{category: Category, depth: int}>|null
     */
    private ?array $treeCache = null;

    /**
     * Request-scoped memoization of postCount()'s per-category totals, keyed by category id.
     * The admin Categories tree view previously ran one COUNT() query per row; this loads
     * every category's count in a single query on first access instead.
     *
     * @var array<int, int>|null
     */
    private ?array $postCountCache = null;

    /**
     * categoriesForPost() results keyed by post id. A listing's template asks for each
     * post's categories more than once, and primeForPosts() fills it for a whole page.
     *
     * @var array<int, array<int, Category>>
     */
    private array $forPostCache = [];

    /**
     * The site's "Uncategorized"-equivalent category id, set by bootstrap.php from the
     * `default_category_id` option after this service is constructed (mirrors how
     * PressConfig's own option layer isn't available at construction time either). Null
     * means no default is configured — a fresh install before the installer runs, or a
     * database untouched by the LP-175 migration.
     */
    private ?int $defaultCategoryId = null;

    public function __construct(
        private readonly Database $database,
        private readonly string $tablePrefix,
        private readonly ?HookManager $hooks = null,
    ) {
    }

    public function setDefaultCategoryId(?int $id): void
    {
        $this->defaultCategoryId = $id;
    }

    public function getDefaultCategoryId(): ?int
    {
        return $this->defaultCategoryId;
    }

    /**
     * Whether $id is the site's configured default category — used to keep it out of the
     * Trash/Delete actions (see trash()/delete()) so a post saved with no category never
     * falls back to a dangling id.
     */
    public function isDefaultCategory(int $id): bool
    {
        return $this->defaultCategoryId !== null && $this->defaultCategoryId === $id;
    }

    /**
     * @throws \InvalidArgumentException if $name is empty or exceeds MAX_NAME_LENGTH
     */
    public function create(string $name, string $description, ?int $parentId = null, ?string $slug = null, ?int $imageId = null, ?string $archiveDisplayMode = null): Category
    {
        $this->validateName($name);
        $slug = $this->generateUniqueSlug($slug !== null && $slug !== '' ? $slug : $name);
        $now = new DateTimeImmutable();

        $id = $this->database->insertGetId(
            'INSERT INTO ' . $this->table() . '
                (name, slug, description, parent_id, menu_order, image_id, archive_display_mode, created_at, updated_at)
             VALUES (:name, :slug, :description, :parent_id, :menu_order, :image_id, :archive_display_mode, :created_at, :updated_at)',
            [
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'parent_id' => $parentId,
                'menu_order' => $this->nextMenuOrder($parentId),
                'image_id' => $imageId,
                'archive_display_mode' => $archiveDisplayMode,
                'created_at' => $now->format('Y-m-d H:i:s'),
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ],
        );

        // A brand-new category can't be its own parent (defensive; the
        // admin UI never offers a not-yet-created category as an option).
        if ($parentId !== null && $parentId === (int) $id) {
            $this->database->execute(
                'UPDATE ' . $this->table() . ' SET parent_id = NULL WHERE id = :id',
                ['id' => (int) $id],
            );
        }

        $this->invalidateCaches();
        $category = $this->findById((int) $id);

        if ($category === null) {
            throw new RuntimeException('Failed to load the category that was just created.');
        }

        $this->hooks?->doAction('category_saved', $category);

        return $category;
    }

    /**
     * $imageId always replaces the stored image outright (null clears it) — unlike $parentId,
     * there is no "keep whatever was there" sentinel, so callers resolve the final value
     * (upload wins over an existing-media pick, which wins over "remove", which wins over
     * keeping the current image) before calling update(), the same resolution order
     * PostsController::save() already uses for featured images.
     *
     * @throws \InvalidArgumentException if $name is empty or exceeds MAX_NAME_LENGTH
     */
    public function update(int $id, string $name, string $description, ?int $parentId = null, ?string $slug = null, ?int $imageId = null, ?string $archiveDisplayMode = null): Category
    {
        $this->validateName($name);
        $existing = $this->findById($id);

        if ($existing === null) {
            throw new RuntimeException("Category {$id} does not exist.");
        }

        // A category can never be its own parent.
        if ($parentId === $id) {
            $parentId = null;
        }

        $slug = $this->generateUniqueSlug($slug !== null && $slug !== '' ? $slug : $name, ignoreId: $id);
        $now = new DateTimeImmutable();

        $this->database->execute(
            'UPDATE ' . $this->table() . '
                SET name = :name, slug = :slug, description = :description,
                    parent_id = :parent_id, image_id = :image_id, archive_display_mode = :archive_display_mode,
                    updated_at = :updated_at
              WHERE id = :id',
            [
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'parent_id' => $parentId,
                'image_id' => $imageId,
                'archive_display_mode' => $archiveDisplayMode,
                'updated_at' => $now->format('Y-m-d H:i:s'),
                'id' => $id,
            ],
        );

        $this->invalidateCaches();
        $category = $this->findById($id);

        if ($category === null) {
            throw new RuntimeException('Failed to load the category that was just updated.');
        }

        $this->hooks?->doAction('category_saved', $category);

        return $category;
    }

    /**
     * Soft-deletes a category — mirrors PostService/PageService's trashed_at pattern.
     * A trashed category is excluded everywhere it would normally show up publicly or be
     * offered for assignment, but stays reachable via findById() for the admin Trash tab.
     * There is no automatic purge; delete() is the only way to actually remove one.
     */
    public function trash(int $id): bool
    {
        // The default category is where every categoryless post falls back to (see
        // assignToPost()) — trashing it would leave that fallback pointing at a dead id.
        if ($this->isDefaultCategory($id)) {
            return false;
        }

        $trashed = $this->database->execute(
            'UPDATE ' . $this->table() . ' SET trashed_at = :trashed_at WHERE id = :id',
            ['trashed_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        ) > 0;

        if ($trashed) {
            $this->invalidateCaches();
            $this->hooks?->doAction('category_trashed', $id);
        }

        return $trashed;
    }

    /**
     * Restores a trashed category. Unlike PostService::restore()/
     * PageService::restore() there is no status to reset — clearing
     * trashed_at alone is enough to make the category publicly visible
     * again, exactly as it was before being trashed.
     */
    public function restore(int $id): bool
    {
        $restored = $this->database->execute(
            'UPDATE ' . $this->table() . ' SET trashed_at = NULL WHERE id = :id',
            ['id' => $id],
        ) > 0;

        if ($restored) {
            $this->invalidateCaches();
            $this->hooks?->doAction('category_restored', $id);
        }

        return $restored;
    }

    /**
     * Orphans any child categories (their parent_id becomes NULL rather
     * than cascading the delete to them), removes this category's
     * post_categories rows, then deletes the category itself.
     */
    public function delete(int $id): bool
    {
        // Same reasoning as trash() above — the default category must always resolve.
        if ($this->isDefaultCategory($id)) {
            return false;
        }

        $deleted = (bool) $this->database->transaction(function () use ($id): int {
            $this->database->execute(
                'UPDATE ' . $this->table() . ' SET parent_id = NULL WHERE parent_id = :parent_id',
                ['parent_id' => $id],
            );

            $this->database->execute(
                'DELETE FROM ' . $this->postCategoriesTable() . ' WHERE category_id = :category_id',
                ['category_id' => $id],
            );

            return $this->database->execute(
                'DELETE FROM ' . $this->table() . ' WHERE id = :id',
                ['id' => $id],
            );
        });

        if ($deleted) {
            $this->invalidateCaches();
            $this->hooks?->doAction('category_deleted', $id);
        }

        return $deleted;
    }

    /**
     * Merges $sourceId into $targetId: every post gains $targetId (via bulkAddToPosts(), so
     * no composite-key collision), $sourceId's rows are dropped, its children are
     * reparented to $targetId, and $sourceId is deleted. If $targetId was itself a child of
     * $sourceId, it's orphaned rather than reparented to itself, since a category can never
     * be its own parent. Returns false without changing anything if $sourceId === $targetId,
     * either doesn't exist, or $sourceId is the default category — merging it away would
     * delete it just as surely as delete() would, so it gets the same refusal (trash()/
     * delete()'s docblocks explain why).
     */
    public function merge(int $sourceId, int $targetId): bool
    {
        if (
            $sourceId === $targetId
            || $this->findById($sourceId) === null
            || $this->findById($targetId) === null
            || $this->isDefaultCategory($sourceId)
        ) {
            return false;
        }

        $this->database->transaction(function () use ($sourceId, $targetId): void {
            $postIds = array_map(
                static fn (array $row): int => (int) $row['post_id'],
                $this->database->fetchAll(
                    'SELECT post_id FROM ' . $this->postCategoriesTable() . ' WHERE category_id = :category_id',
                    ['category_id' => $sourceId],
                ),
            );

            if ($postIds !== []) {
                $this->bulkAddToPosts($postIds, $targetId);
            }

            $this->database->execute(
                'DELETE FROM ' . $this->postCategoriesTable() . ' WHERE category_id = :category_id',
                ['category_id' => $sourceId],
            );

            $this->database->execute(
                'UPDATE ' . $this->table() . ' SET parent_id = :target_id WHERE parent_id = :source_id AND id != :target_id_2',
                ['target_id' => $targetId, 'source_id' => $sourceId, 'target_id_2' => $targetId],
            );

            $this->database->execute(
                'UPDATE ' . $this->table() . ' SET parent_id = NULL WHERE id = :target_id AND parent_id = :source_id',
                ['target_id' => $targetId, 'source_id' => $sourceId],
            );

            $this->database->execute(
                'DELETE FROM ' . $this->table() . ' WHERE id = :id',
                ['id' => $sourceId],
            );
        });

        $this->invalidateCaches();
        $this->hooks?->doAction('category_merged', $sourceId, $targetId);

        return true;
    }

    /**
     * Reassigns each of $categoryIds' parent_id to $parentId (null makes them top-level) —
     * the admin Categories list's "Change parent to…" bulk action. A category whose move
     * would create a cycle (becoming its own parent, or being moved under one of its own
     * descendants) is left untouched rather than aborting the whole batch; every other id
     * still moves. More thorough than the single-edit form's own parent selector, which only
     * excludes a category's direct children (an accepted, narrower gap there — see
     * listAllForParentSelect()'s docblock) rather than checking the full ancestor chain.
     *
     * @param array<int, int> $categoryIds
     * @return int how many categories were actually reparented
     */
    public function bulkChangeParent(array $categoryIds, ?int $parentId): int
    {
        $moved = 0;

        foreach (array_unique(array_map('intval', $categoryIds)) as $categoryId) {
            if ($parentId !== null && ($parentId === $categoryId || $this->isAncestorOf($categoryId, $parentId))) {
                continue;
            }

            $category = $this->findById($categoryId);

            if ($category === null || $category->parentId === $parentId) {
                continue;
            }

            $this->database->execute(
                'UPDATE ' . $this->table() . ' SET parent_id = :parent_id, updated_at = :updated_at WHERE id = :id',
                [
                    'parent_id' => $parentId,
                    'updated_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
                    'id' => $categoryId,
                ],
            );

            // Invalidated per-iteration, not once after the loop: a later id's
            // isAncestorOf() cycle check must see this reparent's effect, since it walks
            // ancestors() -> findById() to detect cycles across the whole batch.
            $this->invalidateCaches();
            $moved++;
        }

        return $moved;
    }

    /**
     * Whether $ancestorId appears in $descendantId's own ancestor chain — the cycle check
     * bulkChangeParent() needs: moving $ancestorId under something in its own descendant
     * tree would otherwise create a loop.
     */
    private function isAncestorOf(int $ancestorId, int $descendantId): bool
    {
        foreach ($this->ancestors($descendantId) as $ancestor) {
            if ($ancestor->id === $ancestorId) {
                return true;
            }
        }

        return false;
    }

    public function findById(int $id): ?Category
    {
        if (array_key_exists($id, $this->byIdCache)) {
            return $this->byIdCache[$id];
        }

        if ($this->byIdComplete) {
            return $this->byIdCache[$id] = null;
        }

        if (++$this->byIdMisses >= 2) {
            // Categories are a small table, so one full read beats a query per distinct id.
            foreach ($this->database->fetchAll('SELECT * FROM ' . $this->table()) as $row) {
                $category = $this->hydrate($row);
                $this->byIdCache[$category->id] = $category;
            }

            $this->byIdComplete = true;

            return $this->byIdCache[$id] ?? null;
        }

        $row = $this->database->fetchOne('SELECT * FROM ' . $this->table() . ' WHERE id = :id', ['id' => $id]);

        return $this->byIdCache[$id] = ($row === null ? null : $this->hydrate($row));
    }

    /**
     * Excludes trashed categories — a trashed category's archive/feed must
     * 404 like any other unknown slug, not keep serving stale content.
     */
    public function findBySlug(string $slug): ?Category
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . ' WHERE slug = :slug AND trashed_at IS NULL',
            ['slug' => $slug],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Excludes trashed categories, matching findBySlug()'s exclusion —
     * backs findByPath()'s segment-by-segment hierarchical URL resolution.
     */
    public function findBySlugAndParent(string $slug, ?int $parentId): ?Category
    {
        $row = $parentId === null
            ? $this->database->fetchOne(
                'SELECT * FROM ' . $this->table() . ' WHERE slug = :slug AND parent_id IS NULL AND trashed_at IS NULL',
                ['slug' => $slug],
            )
            : $this->database->fetchOne(
                'SELECT * FROM ' . $this->table() . ' WHERE slug = :slug AND parent_id = :parent_id AND trashed_at IS NULL',
                ['slug' => $slug, 'parent_id' => $parentId],
            );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Resolves a hierarchical URL's segments (root-first) to the leaf category, requiring each
     * segment to match the previous segment's actual child — a URL with a missing or wrong
     * ancestor prefix returns null rather than resolving by its final slug alone, mirroring
     * PageService::findByPath(). Category slugs are globally unique regardless of nesting, so
     * SiteController::category() still offers a legacy-redirect fallback via findBySlug() for
     * old bookmarked/indexed flat links to a category that has since gained a parent.
     *
     * @param array<int, string> $segments
     */
    public function findByPath(array $segments): ?Category
    {
        $parentId = null;
        $category = null;

        foreach ($segments as $segment) {
            $category = $this->findBySlugAndParent($segment, $parentId);

            if ($category === null) {
                return null;
            }

            $parentId = $category->id;
        }

        return $category;
    }

    /**
     * Root-first ancestor chain, empty for a top-level category — mirrors
     * PageService::ancestors() exactly, including its cycle-safety cap.
     *
     * @return array<int, Category>
     */
    public function ancestors(int $categoryId): array
    {
        $chain = [];
        $current = $this->findById($categoryId);
        $hops = 0;

        while ($current !== null && $current->parentId !== null && $hops < 50) {
            $parent = $this->findById($current->parentId);

            if ($parent === null) {
                break;
            }

            $chain[] = $parent;
            $current = $parent;
            $hops++;
        }

        return array_reverse($chain);
    }

    /**
     * Case-insensitive lookup, falling back to create() — mirrors
     * TagService::findOrCreateByName(), the same "don't let 'Sci-Fi' and
     * 'sci-fi' become two different terms" guard. Backs the post editor's
     * "Create categories while editing" affordance: typing a name that
     * already exists reuses that category instead of creating a
     * near-duplicate with a numeric-suffixed slug.
     */
    public function findOrCreateByName(string $name, ?int $parentId = null): Category
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . ' WHERE LOWER(name) = LOWER(:name)',
            ['name' => $name],
        );

        if ($row !== null) {
            return $this->hydrate($row);
        }

        return $this->create($name, '', $parentId);
    }

    /**
     * Excludes trashed categories, matching every other default-listing
     * method here — see trash()'s docblock.
     *
     * @return array<int, Category>
     */
    public function listAll(): array
    {
        $rows = $this->database->fetchAll('SELECT * FROM ' . $this->table() . ' WHERE trashed_at IS NULL ORDER BY name ASC');

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * Non-trashed categories with their assigned post count, for the
     * admin list's default ("All") view — one query rather than one
     * COUNT() per category. $filters backs the admin list's Search &
     * Filter panel; an empty array behaves identically to the old
     * no-argument form.
     *
     * @param array{term?: string, parentId?: int, minPosts?: int, dateFrom?: string, dateTo?: string} $filters
     *     term: matches name or slug (LIKE). parentId: exact match on parent_id.
     *     minPosts: category must have at least this many assigned posts.
     *     dateFrom/dateTo: created_at date range, inclusive, as Y-m-d strings.
     * @return array<int, array{category: Category, postCount: int}>
     */
    public function listAllWithPostCounts(array $filters = []): array
    {
        $sql = 'SELECT c.*, COUNT(pc.post_id) AS post_count
                  FROM ' . $this->table() . ' c
                  LEFT JOIN ' . $this->postCategoriesTable() . ' pc ON pc.category_id = c.id
                 WHERE c.trashed_at IS NULL';
        $params = [];

        $term = trim((string) ($filters['term'] ?? ''));

        if ($term !== '') {
            $sql .= ' AND (c.name LIKE :term_name OR c.slug LIKE :term_slug)';
            $params['term_name'] = '%' . $term . '%';
            $params['term_slug'] = '%' . $term . '%';
        }

        $parentId = (int) ($filters['parentId'] ?? 0);

        if ($parentId > 0) {
            $sql .= ' AND c.parent_id = :parent_id';
            $params['parent_id'] = $parentId;
        }

        $dateFrom = (string) ($filters['dateFrom'] ?? '');

        if ($dateFrom !== '') {
            $sql .= ' AND c.created_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        $dateTo = (string) ($filters['dateTo'] ?? '');

        if ($dateTo !== '') {
            $sql .= ' AND c.created_at <= :date_to';
            $params['date_to'] = $dateTo . ' 23:59:59';
        }

        $sql .= ' GROUP BY c.id';

        $minPosts = (int) ($filters['minPosts'] ?? 0);

        // A bound parameter here compares as SQLite's TEXT storage class against post_count's
        // INTEGER class (neither side has column affinity to trigger numeric coercion), which
        // always evaluates false — interpolated directly since $minPosts is already int-cast.
        if ($minPosts > 0) {
            $sql .= ' HAVING post_count >= ' . $minPosts;
        }

        $sql .= ' ORDER BY c.name ASC';

        $rows = $this->database->fetchAll($sql, $params);

        return array_map(
            fn (array $row): array => ['category' => $this->hydrate($row), 'postCount' => (int) $row['post_count']],
            $rows,
        );
    }

    /**
     * Trashed categories with their assigned post count, for the admin
     * list's Trash tab — same shape as listAllWithPostCounts(), ordered
     * most-recently-trashed first so the newest arrivals surface at the
     * top, matching PageService's Trash tab convention.
     *
     * @return array<int, array{category: Category, postCount: int}>
     */
    public function listTrashedWithPostCounts(): array
    {
        $rows = $this->database->fetchAll(
            'SELECT c.*, COUNT(pc.post_id) AS post_count
               FROM ' . $this->table() . ' c
               LEFT JOIN ' . $this->postCategoriesTable() . ' pc ON pc.category_id = c.id
              WHERE c.trashed_at IS NOT NULL
              GROUP BY c.id
              ORDER BY c.trashed_at DESC',
        );

        return array_map(
            fn (array $row): array => ['category' => $this->hydrate($row), 'postCount' => (int) $row['post_count']],
            $rows,
        );
    }

    public function trashedCount(): int
    {
        return (int) $this->database->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE trashed_at IS NOT NULL',
        );
    }

    /**
     * Permanently deletes every currently-trashed category via delete(), so
     * each one gets the same child-orphaning/post_categories cleanup a
     * single Delete Permanently would — not a bare bulk DELETE.
     *
     * @return int how many categories were removed
     */
    public function emptyTrash(): int
    {
        $trashedIds = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->database->fetchAll('SELECT id FROM ' . $this->table() . ' WHERE trashed_at IS NOT NULL'),
        );

        $removed = 0;

        foreach ($trashedIds as $trashedId) {
            if ($this->delete($trashedId)) {
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * Non-trashed category count — the admin list's "All (N)" status
     * link, matching Posts'/Pages' own status-count tabs. A single
     * COUNT() rather than count(listAll()), since the admin view needs
     * this total even while viewing the Trash tab, where listAll()'s
     * full row set (and its unrelated ORDER BY name) would otherwise be
     * fetched for nothing.
     */
    public function count(): int
    {
        return (int) $this->database->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE trashed_at IS NULL',
        );
    }

    /**
     * A flat list of {id, name} suitable for a "Parent Category" select,
     * excluding $excludeId itself and its direct children (so a category
     * can't be made the parent of its own parent one level up — deeper
     * cycles are an accepted gap for this basic, non-tree parent selector).
     *
     * @return array<int, array{id: int, name: string}>
     */
    public function listAllForParentSelect(?int $excludeId = null): array
    {
        if ($excludeId === null) {
            $rows = $this->database->fetchAll('SELECT id, name FROM ' . $this->table() . ' WHERE trashed_at IS NULL ORDER BY name ASC');
        } else {
            $rows = $this->database->fetchAll(
                'SELECT id, name FROM ' . $this->table() . '
                    WHERE trashed_at IS NULL AND id != :exclude_id AND (parent_id IS NULL OR parent_id != :exclude_id_2)
                 ORDER BY name ASC',
                ['exclude_id' => $excludeId, 'exclude_id_2' => $excludeId],
            );
        }

        return array_map(
            static fn (array $row): array => ['id' => (int) $row['id'], 'name' => (string) $row['name']],
            $rows,
        );
    }

    /**
     * A depth-tagged {id, name, depth} list for admin "Parent Category" pickers — combines
     * listAllForTree()'s hierarchical order with listAllForParentSelect()'s cycle-prevention
     * exclusion. Pass no $excludeId for a plain list with nothing excluded.
     *
     * @return array<int, array{id: int, name: string, depth: int}>
     */
    public function listAllForParentPicker(?int $excludeId = null): array
    {
        $flattened = array_map(
            static fn (array $row): array => ['id' => $row['category']->id, 'name' => $row['category']->name, 'parentId' => $row['category']->parentId, 'depth' => $row['depth']],
            $this->listAllForTree(),
        );

        if ($excludeId === null) {
            return array_map(
                static fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'depth' => $row['depth']],
                $flattened,
            );
        }

        return array_values(array_map(
            static fn (array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'depth' => $row['depth']],
            array_filter(
                $flattened,
                static fn (array $row): bool => $row['id'] !== $excludeId && $row['parentId'] !== $excludeId,
            ),
        ));
    }

    /**
     * Non-trashed categories as a flat, depth-tagged list in hierarchical
     * document order (a parent immediately followed by its own children,
     * siblings in their manually-set menu_order, then the next sibling) —
     * backs the admin Categories list's own tree view as well as the
     * admin Menus screen's "Add Categories" panel, mirroring
     * PageService::listAllForTree()'s shape so a subcategory renders
     * indented under its parent there instead of in the same flat,
     * alphabetized list listAll() produces. Sibling order here reflects
     * CategoryService::reorder()'s manual drag-and-drop ordering, not
     * listAll()'s alphabetical order — every other caller of this method
     * (Menus, the Post editor's category tree, the Categories widget)
     * inherits that same manual order, matching how Pages' own
     * hand-ordered menu_order already flows through everywhere Pages are
     * listed hierarchically.
     *
     * @return array<int, array{category: Category, depth: int}>
     */
    public function listAllForTree(): array
    {
        if ($this->treeCache !== null) {
            return $this->treeCache;
        }

        $rows = $this->database->fetchAll(
            'SELECT * FROM ' . $this->table() . ' WHERE trashed_at IS NULL ORDER BY parent_id, menu_order, id',
        );

        return $this->treeCache = $this->flattenForTree(array_map($this->hydrate(...), $rows), null, 0);
    }

    /**
     * @param array<int, Category> $categories
     * @return array<int, array{category: Category, depth: int}>
     */
    private function flattenForTree(array $categories, ?int $parentId, int $depth): array
    {
        $result = [];

        foreach ($categories as $category) {
            if ($category->parentId !== $parentId) {
                continue;
            }

            $result[] = ['category' => $category, 'depth' => $depth];
            $result = [...$result, ...$this->flattenForTree($categories, $category->id, $depth + 1)];
        }

        return $result;
    }

    /**
     * Excludes trashed categories — a post keeps its post_categories row
     * for a trashed category (trashing never touches assignments), but it
     * must stop appearing as a clickable badge/link once its own archive
     * page 404s, matching findBySlug()'s exclusion.
     *
     * @return array<int, Category>
     */
    public function categoriesForPost(int $postId): array
    {
        if (!array_key_exists($postId, $this->forPostCache)) {
            $this->primeForPosts([$postId]);
        }

        return $this->forPostCache[$postId] ?? [];
    }

    /**
     * Loads the categories of every post on a listing page in one query, so the
     * template's per-post categoriesForPost() calls cost nothing.
     *
     * @param array<int, int> $postIds
     */
    public function primeForPosts(array $postIds): void
    {
        $ids = array_values(array_diff(
            array_unique(array_filter(array_map('intval', $postIds))),
            array_keys($this->forPostCache),
        ));

        if ($ids === []) {
            return;
        }

        // One named placeholder per id: real prepared statements reject a repeated name.
        $params = [];
        $placeholders = [];

        foreach ($ids as $index => $id) {
            $params['post' . $index] = $id;
            $placeholders[] = ':post' . $index;
            $this->forPostCache[$id] = [];
        }

        $rows = $this->database->fetchAll(
            'SELECT c.*, pc.post_id AS assigned_post_id FROM ' . $this->table() . ' c
                INNER JOIN ' . $this->postCategoriesTable() . ' pc ON pc.category_id = c.id
             WHERE pc.post_id IN (' . implode(', ', $placeholders) . ') AND c.trashed_at IS NULL
             ORDER BY c.name ASC',
            $params,
        );

        foreach ($rows as $row) {
            $category = $this->hydrate($row);
            $this->forPostCache[(int) $row['assigned_post_id']][] = $category;
            // Category links resolve ancestors through findById(), which this row already answers.
            $this->byIdCache[$category->id] ??= $category;
        }
    }

    /**
     * Backed by a single request-scoped GROUP BY query rather than one COUNT() per call — the
     * admin Categories tree view calls this once per row, which used to mean one query per
     * category on that screen alone.
     */
    public function postCount(int $categoryId): int
    {
        if ($this->postCountCache === null) {
            $rows = $this->database->fetchAll(
                'SELECT category_id, COUNT(*) AS post_count FROM ' . $this->postCategoriesTable() . ' GROUP BY category_id',
            );

            $this->postCountCache = [];

            foreach ($rows as $row) {
                $this->postCountCache[(int) $row['category_id']] = (int) $row['post_count'];
            }
        }

        return $this->postCountCache[$categoryId] ?? 0;
    }

    /**
     * Replaces every category assignment for a post with $categoryIds. An empty (or
     * all-invalid) $categoryIds falls back to the site's default category — set via
     * setDefaultCategoryId() — the same "always assign something" behavior classic
     * WordPress' own Uncategorized category provides. The fallback id is re-checked against
     * findById() rather than trusted blindly, so a stale default_category_id (the category
     * row was removed outside the normal trash()/delete() path, which otherwise refuses to
     * remove it) leaves the post genuinely categoryless instead of referencing a dead id.
     *
     * @param array<int, int|string> $categoryIds
     */
    public function assignToPost(int $postId, array $categoryIds): void
    {
        $ids = array_values(array_unique(array_filter(
            array_map('intval', $categoryIds),
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === [] && $this->defaultCategoryId !== null && $this->findById($this->defaultCategoryId) !== null) {
            $ids = [$this->defaultCategoryId];
        }

        $this->database->transaction(function () use ($postId, $ids): void {
            $this->database->execute(
                'DELETE FROM ' . $this->postCategoriesTable() . ' WHERE post_id = :post_id',
                ['post_id' => $postId],
            );

            foreach ($ids as $categoryId) {
                $this->database->execute(
                    'INSERT INTO ' . $this->postCategoriesTable() . ' (post_id, category_id) VALUES (:post_id, :category_id)',
                    ['post_id' => $postId, 'category_id' => $categoryId],
                );
            }
        });

        $this->postCountCache = null;
        $this->forPostCache = [];
    }

    /**
     * Adds $categoryId to each post's existing assignments without touching others already
     * assigned — unlike assignToPost(), which replaces the full set. Uses check-then-insert
     * rather than `ON DUPLICATE KEY` to stay portable to the SQLite-backed unit tests.
     *
     * @param array<int, int> $postIds
     * @return int how many posts actually gained the assignment
     */
    public function bulkAddToPosts(array $postIds, int $categoryId): int
    {
        $added = 0;

        foreach (array_unique(array_map('intval', $postIds)) as $postId) {
            $exists = $this->database->fetchOne(
                'SELECT 1 FROM ' . $this->postCategoriesTable() . ' WHERE post_id = :post_id AND category_id = :category_id',
                ['post_id' => $postId, 'category_id' => $categoryId],
            ) !== null;

            if ($exists) {
                continue;
            }

            $this->database->execute(
                'INSERT INTO ' . $this->postCategoriesTable() . ' (post_id, category_id) VALUES (:post_id, :category_id)',
                ['post_id' => $postId, 'category_id' => $categoryId],
            );

            $added++;
        }

        if ($added > 0) {
            $this->postCountCache = null;
            $this->forPostCache = [];
        }

        return $added;
    }

    /**
     * Moves $draggedId to a position immediately before/after $targetId
     * among their shared siblings (admin Categories tree view's
     * drag-and-drop) — mirrors PageService::reorder() exactly. $targetId
     * must share $draggedId's parentId; a request that fails this check
     * is a silent no-op. This method never changes parent_id.
     */
    public function reorder(int $draggedId, int $targetId, string $position): bool
    {
        $dragged = $this->findById($draggedId);

        if ($dragged === null) {
            return false;
        }

        $siblings = $this->database->fetchAll(
            $dragged->parentId === null
                ? 'SELECT id FROM ' . $this->table() . ' WHERE parent_id IS NULL ORDER BY menu_order, id'
                : 'SELECT id FROM ' . $this->table() . ' WHERE parent_id = :parent_id ORDER BY menu_order, id',
            $dragged->parentId === null ? [] : ['parent_id' => $dragged->parentId],
        );

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $siblings);
        $remaining = array_values(array_filter($ids, static fn (int $id): bool => $id !== $draggedId));

        $targetIndex = array_search($targetId, $remaining, true);

        if ($targetIndex === false) {
            return false;
        }

        $insertAt = $position === 'after' ? $targetIndex + 1 : $targetIndex;
        array_splice($remaining, $insertAt, 0, [$draggedId]);

        $this->database->transaction(function () use ($remaining): void {
            foreach ($remaining as $order => $id) {
                $this->database->execute(
                    'UPDATE ' . $this->table() . ' SET menu_order = :menu_order WHERE id = :id',
                    ['menu_order' => $order, 'id' => $id],
                );
            }
        });

        $this->invalidateCaches();

        return true;
    }

    /**
     * Clears every request-scoped cache — called by any method that changes a category's
     * stored fields, its position in the hierarchy, or its post assignments, so the next
     * findById()/listAllForTree()/postCount() call reflects the change instead of serving a
     * stale memoized value.
     */
    private function invalidateCaches(): void
    {
        $this->byIdCache = [];
        $this->byIdMisses = 0;
        $this->byIdComplete = false;
        $this->treeCache = null;
        $this->postCountCache = null;
        $this->forPostCache = [];
    }

    /**
     * The next menu_order value for a new sibling under $parentId, so a
     * new category lands at the end of its sibling group — mirrors
     * PageService's own private helper of the same name.
     */
    private function nextMenuOrder(?int $parentId): int
    {
        $max = $parentId === null
            ? $this->database->fetchColumn('SELECT MAX(menu_order) FROM ' . $this->table() . ' WHERE parent_id IS NULL')
            : $this->database->fetchColumn('SELECT MAX(menu_order) FROM ' . $this->table() . ' WHERE parent_id = :parent_id', ['parent_id' => $parentId]);

        return $max === null ? 0 : ((int) $max) + 1;
    }

    /**
     * @throws \InvalidArgumentException if $name is empty or exceeds MAX_NAME_LENGTH
     */
    private function validateName(string $name): void
    {
        if (trim($name) === '') {
            throw new \InvalidArgumentException('A name is required.');
        }

        if (mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new \InvalidArgumentException('The name cannot be longer than ' . self::MAX_NAME_LENGTH . ' characters.');
        }
    }

    private function generateUniqueSlug(string $source, ?int $ignoreId = null): string
    {
        $base = $this->slugify($source);
        $slug = $base;
        $suffix = 2;

        while ($this->slugExists($slug, $ignoreId)) {
            $slug = $base . '-' . $suffix;
            $suffix++;
        }

        return $slug;
    }

    private function slugExists(string $slug, ?int $ignoreId): bool
    {
        $sql = 'SELECT id FROM ' . $this->table() . ' WHERE slug = :slug';
        $params = ['slug' => $slug];

        if ($ignoreId !== null) {
            $sql .= ' AND id != :id';
            $params['id'] = $ignoreId;
        }

        return $this->database->fetchOne($sql, $params) !== null;
    }

    private function slugify(string $name): string
    {
        $slug = strtolower(trim($name));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return $slug === '' ? 'category' : $slug;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Category
    {
        return new Category(
            id: (int) $row['id'],
            name: (string) $row['name'],
            slug: (string) $row['slug'],
            description: (string) ($row['description'] ?? ''),
            parentId: $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            updatedAt: new DateTimeImmutable((string) $row['updated_at']),
            trashedAt: isset($row['trashed_at']) ? new DateTimeImmutable((string) $row['trashed_at']) : null,
            imageId: isset($row['image_id']) ? (int) $row['image_id'] : null,
            menuOrder: isset($row['menu_order']) ? (int) $row['menu_order'] : 0,
            archiveDisplayMode: isset($row['archive_display_mode']) ? (string) $row['archive_display_mode'] : null,
        );
    }

    private function table(): string
    {
        return $this->tablePrefix . 'categories';
    }

    private function postCategoriesTable(): string
    {
        return $this->tablePrefix . 'post_categories';
    }
}
