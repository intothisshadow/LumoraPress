<?php

/**
 * Tag CRUD, slug generation, and the many-to-many relationship with posts.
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
use LumoraPress\Models\Tag;
use RuntimeException;

/**
 * Tag CRUD, slug generation, and the post relationship via {prefix}post_tags.
 * Non-hierarchical, and typically created on the fly: assignToPost() takes tag names, not
 * ids, resolved through findOrCreateByName(). See CategoryService's docblock for why every
 * query uses a distinct placeholder name per occurrence.
 */
final class TagService
{
    /**
     * Matches the `name` column's `VARCHAR(191)` width
     * (`0008_create_tags_tables.sql`) and CategoryService::MAX_NAME_LENGTH
     * — same reasoning as there: the longest string a typical MySQL/
     * MariaDB unique-indexable utf8mb4 column can hold.
     */
    public const MAX_NAME_LENGTH = 191;

    /**
     * Request-scoped findById() memoization, mirroring CategoryService::$byIdCache — a single
     * request routinely resolves the same tag id more than once (the Post editor's tag bridge,
     * a tag archive page's own findById() during breadcrumb/related-content rendering). Holds
     * null for a confirmed miss too, so a repeated lookup for a nonexistent id doesn't
     * re-query. Cleared by any method that can change a tag's stored fields or post
     * assignments.
     *
     * @var array<int, Tag|null>
     */
    private array $byIdCache = [];

    /**
     * Request-scoped memoization of postCount()'s per-tag totals, keyed by tag id — mirrors
     * CategoryService::$postCountCache exactly. Loads every tag's count in a single GROUP BY
     * query on first access instead of one COUNT() per call.
     *
     * @var array<int, int>|null
     */
    private ?array $postCountCache = null;

    /**
     * tagsForPost() results keyed by post id, mirroring CategoryService::$forPostCache.
     *
     * @var array<int, array<int, Tag>>
     */
    private array $forPostCache = [];

    public function __construct(
        private readonly Database $database,
        private readonly string $tablePrefix,
        private readonly ?HookManager $hooks = null,
    ) {
    }

    /**
     * @throws \InvalidArgumentException if $name is empty or exceeds MAX_NAME_LENGTH
     */
    public function create(string $name, string $description, ?string $slug = null): Tag
    {
        $this->validateName($name);

        $slug = $this->generateUniqueSlug($slug !== null && $slug !== '' ? $slug : $name);
        $now = new DateTimeImmutable();

        $id = $this->database->insertGetId(
            'INSERT INTO ' . $this->table() . '
                (name, slug, description, created_at, updated_at)
             VALUES (:name, :slug, :description, :created_at, :updated_at)',
            [
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'created_at' => $now->format('Y-m-d H:i:s'),
                'updated_at' => $now->format('Y-m-d H:i:s'),
            ],
        );

        $this->invalidateCaches();
        $tag = $this->findById((int) $id);

        if ($tag === null) {
            throw new RuntimeException('Failed to load the tag that was just created.');
        }

        $this->hooks?->doAction('tag_saved', $tag);

        return $tag;
    }

    /**
     * @throws \InvalidArgumentException if $name is empty or exceeds MAX_NAME_LENGTH
     */
    public function update(int $id, string $name, string $description, ?string $slug = null): Tag
    {
        $this->validateName($name);

        $existing = $this->findById($id);

        if ($existing === null) {
            throw new RuntimeException("Tag {$id} does not exist.");
        }

        $slug = $this->generateUniqueSlug($slug !== null && $slug !== '' ? $slug : $name, ignoreId: $id);
        $now = new DateTimeImmutable();

        $this->database->execute(
            'UPDATE ' . $this->table() . '
                SET name = :name, slug = :slug, description = :description, updated_at = :updated_at
              WHERE id = :id',
            [
                'name' => $name,
                'slug' => $slug,
                'description' => $description,
                'updated_at' => $now->format('Y-m-d H:i:s'),
                'id' => $id,
            ],
        );

        // Invalidated before the re-fetch below, not after — findById() at the top of this
        // method already primed the cache with the pre-update row, and a stale byIdCache hit
        // here would hand the caller back the value it just asked to change.
        $this->invalidateCaches();
        $tag = $this->findById($id);

        if ($tag === null) {
            throw new RuntimeException('Failed to load the tag that was just updated.');
        }

        $this->hooks?->doAction('tag_saved', $tag);

        return $tag;
    }

    /**
     * Soft-deletes a tag — mirrors CategoryService::trash()'s trashed_at
     * pattern. A trashed tag is excluded everywhere it would normally
     * show up publicly or be offered for assignment/autocomplete, but
     * stays reachable via findById() for the admin Trash tab. There is
     * no automatic purge; delete() is the only way to actually remove one.
     */
    public function trash(int $id): bool
    {
        $trashed = $this->database->execute(
            'UPDATE ' . $this->table() . ' SET trashed_at = :trashed_at WHERE id = :id',
            ['trashed_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        ) > 0;

        if ($trashed) {
            $this->invalidateCaches();
            $this->hooks?->doAction('tag_trashed', $id);
        }

        return $trashed;
    }

    /**
     * Restores a trashed tag. Unlike PostService::restore()/
     * PageService::restore() there is no status to reset — clearing
     * trashed_at alone is enough to make the tag publicly visible again,
     * exactly as it was before being trashed.
     */
    public function restore(int $id): bool
    {
        $restored = $this->database->execute(
            'UPDATE ' . $this->table() . ' SET trashed_at = NULL WHERE id = :id',
            ['id' => $id],
        ) > 0;

        if ($restored) {
            $this->invalidateCaches();
            $this->hooks?->doAction('tag_restored', $id);
        }

        return $restored;
    }

    public function delete(int $id): bool
    {
        $deleted = (bool) $this->database->transaction(function () use ($id): int {
            $this->database->execute(
                'DELETE FROM ' . $this->postTagsTable() . ' WHERE tag_id = :tag_id',
                ['tag_id' => $id],
            );

            return $this->database->execute(
                'DELETE FROM ' . $this->table() . ' WHERE id = :id',
                ['id' => $id],
            );
        });

        $this->invalidateCaches();

        if ($deleted) {
            $this->hooks?->doAction('tag_deleted', $id);
        }

        return $deleted;
    }

    /**
     * Merges $sourceId into $targetId: every post gains $targetId (existence-checked first
     * to avoid a composite-key collision), $sourceId's rows are dropped, and $sourceId is
     * deleted. Tags have no hierarchy to reparent, unlike CategoryService::merge(). Returns
     * false without changing anything if $sourceId === $targetId or either doesn't exist.
     */
    public function merge(int $sourceId, int $targetId): bool
    {
        if ($sourceId === $targetId || $this->findById($sourceId) === null || $this->findById($targetId) === null) {
            return false;
        }

        $this->database->transaction(function () use ($sourceId, $targetId): void {
            $postIds = array_map(
                static fn (array $row): int => (int) $row['post_id'],
                $this->database->fetchAll(
                    'SELECT post_id FROM ' . $this->postTagsTable() . ' WHERE tag_id = :tag_id',
                    ['tag_id' => $sourceId],
                ),
            );

            foreach ($postIds as $postId) {
                $exists = $this->database->fetchOne(
                    'SELECT 1 FROM ' . $this->postTagsTable() . ' WHERE post_id = :post_id AND tag_id = :tag_id',
                    ['post_id' => $postId, 'tag_id' => $targetId],
                ) !== null;

                if (!$exists) {
                    $this->database->execute(
                        'INSERT INTO ' . $this->postTagsTable() . ' (post_id, tag_id) VALUES (:post_id, :tag_id)',
                        ['post_id' => $postId, 'tag_id' => $targetId],
                    );
                }
            }

            $this->database->execute(
                'DELETE FROM ' . $this->postTagsTable() . ' WHERE tag_id = :tag_id',
                ['tag_id' => $sourceId],
            );

            $this->database->execute(
                'DELETE FROM ' . $this->table() . ' WHERE id = :id',
                ['id' => $sourceId],
            );
        });

        $this->invalidateCaches();
        $this->hooks?->doAction('tag_merged', $sourceId, $targetId);

        return true;
    }

    /**
     * Deletes every tag with zero assigned posts (the admin Tags list's
     * "Remove unused tags" bulk action) — a one-click cleanup for tags
     * left behind once their last post was untagged/deleted/edited,
     * rather than requiring an administrator to hunt them down one at a
     * time. Returns the number of tags removed.
     */
    public function deleteUnused(): int
    {
        $ids = array_map(
            static fn (array $row): int => (int) $row['id'],
            $this->database->fetchAll(
                'SELECT t.id FROM ' . $this->table() . ' t
                    LEFT JOIN ' . $this->postTagsTable() . ' pt ON pt.tag_id = t.id
                 WHERE pt.tag_id IS NULL AND t.trashed_at IS NULL',
            ),
        );

        foreach ($ids as $id) {
            $this->delete($id);
        }

        return count($ids);
    }

    public function findById(int $id): ?Tag
    {
        if (array_key_exists($id, $this->byIdCache)) {
            return $this->byIdCache[$id];
        }

        $row = $this->database->fetchOne('SELECT * FROM ' . $this->table() . ' WHERE id = :id', ['id' => $id]);

        return $this->byIdCache[$id] = ($row === null ? null : $this->hydrate($row));
    }

    /**
     * Excludes trashed tags — a trashed tag's archive/feed must 404 like
     * any other unknown slug, not keep serving stale content.
     */
    public function findBySlug(string $slug): ?Tag
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . ' WHERE slug = :slug AND trashed_at IS NULL',
            ['slug' => $slug],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Case-insensitive lookup, falling back to create() — this is what
     * prevents "Sci-Fi" and "sci-fi" from becoming two different tags.
     * The first-created casing wins on reuse.
     */
    public function findOrCreateByName(string $name): Tag
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . ' WHERE LOWER(name) = LOWER(:name)',
            ['name' => $name],
        );

        if ($row !== null) {
            $tag = $this->hydrate($row);

            // Typing a previously-trashed tag's name back into a post
            // should just work like tagging with any other existing
            // name — silently restoring it is friendlier than either
            // reviving it invisibly-still-trashed (assignToPost() would
            // attach the post, but tagsForPost()/the admin list would
            // never show it again) or creating a same-named duplicate.
            if ($tag->isTrashed()) {
                $this->restore($tag->id);
                $tag = $this->findById($tag->id) ?? $tag;
            }

            return $tag;
        }

        return $this->create($name, '');
    }

    /**
     * Excludes trashed tags, matching every other default-listing method
     * here — see trash()'s docblock.
     *
     * @return array<int, Tag>
     */
    public function listAll(): array
    {
        $rows = $this->database->fetchAll('SELECT * FROM ' . $this->table() . ' WHERE trashed_at IS NULL ORDER BY name ASC');

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * Server-side search backing the Post editor's tag-input autocomplete
     * widget (`admin/views/posts/new.php`, `tag-input.js`) — a small,
     * name-only, LIKE-filtered result set queried per keystroke instead of
     * every tag's name being preloaded into the page and filtered
     * client-side (the widget's original approach), which grew both the
     * page payload and the in-browser filtering cost linearly with the
     * site's total tag count. An empty term returns no results, matching
     * the widget's own behavior of never showing suggestions before the
     * admin has typed anything.
     *
     * @return array<int, string>
     */
    public function searchNames(string $term, int $limit = 10): array
    {
        $term = trim($term);

        if ($term === '') {
            return [];
        }

        $rows = $this->database->fetchAll(
            'SELECT name FROM ' . $this->table() . ' WHERE trashed_at IS NULL AND name LIKE :term ORDER BY name ASC LIMIT ' . max(1, $limit),
            ['term' => '%' . $term . '%'],
        );

        return array_map(static fn (array $row): string => (string) $row['name'], $rows);
    }

    /**
     * Non-trashed tag count — the admin list's "All (N)" status link,
     * matching Posts'/Pages'/Categories' own status-count conventions. A
     * single COUNT() rather than count(listAll()), which would otherwise
     * fetch and hydrate every row just to discard them.
     */
    public function count(): int
    {
        return (int) $this->database->fetchColumn('SELECT COUNT(*) FROM ' . $this->table() . ' WHERE trashed_at IS NULL');
    }

    /**
     * $filters backs the admin list's Search & Filter panel; an empty array
     * behaves identically to the old no-argument form. "Last used" has no
     * dedicated column — it's derived as the newest created_at among a
     * tag's assigned posts, since that's what "used" actually means and
     * avoids a schema change to track it separately.
     *
     * @param array{term?: string, minPosts?: int, dateFrom?: string, dateTo?: string, lastUsedFrom?: string, lastUsedTo?: string} $filters
     *     term: matches name or slug (LIKE). minPosts: tag must have at least this many
     *     assigned posts. dateFrom/dateTo: created_at date range, inclusive, as Y-m-d
     *     strings. lastUsedFrom/lastUsedTo: same, but against the derived last-used date.
     * @return array<int, array{tag: Tag, postCount: int, lastUsedAt: ?DateTimeImmutable}>
     */
    public function listAllWithPostCounts(array $filters = []): array
    {
        $conditions = ['t.trashed_at IS NULL'];
        $params = [];

        $term = trim((string) ($filters['term'] ?? ''));

        if ($term !== '') {
            $conditions[] = '(t.name LIKE :term_name OR t.slug LIKE :term_slug)';
            $params['term_name'] = '%' . $term . '%';
            $params['term_slug'] = '%' . $term . '%';
        }

        $dateFrom = (string) ($filters['dateFrom'] ?? '');

        if ($dateFrom !== '') {
            $conditions[] = 't.created_at >= :date_from';
            $params['date_from'] = $dateFrom . ' 00:00:00';
        }

        $dateTo = (string) ($filters['dateTo'] ?? '');

        if ($dateTo !== '') {
            $conditions[] = 't.created_at <= :date_to';
            $params['date_to'] = $dateTo . ' 23:59:59';
        }

        $sql = 'SELECT t.*, COUNT(pt.post_id) AS post_count, MAX(p.created_at) AS last_used_at
                  FROM ' . $this->table() . ' t
                  LEFT JOIN ' . $this->postTagsTable() . ' pt ON pt.tag_id = t.id
                  LEFT JOIN ' . $this->postsTable() . ' p ON p.id = pt.post_id';

        // $conditions always holds the trashed_at filter, so WHERE is unconditional.
        $sql .= ' WHERE ' . implode(' AND ', $conditions) . ' GROUP BY t.id';

        $having = [];

        // Interpolated directly (already int/string-cast above), matching
        // CategoryService::listAllWithPostCounts()'s own minPosts handling —
        // a bound parameter compares as SQLite's TEXT storage class against
        // post_count's INTEGER class and never matches.
        $minPosts = (int) ($filters['minPosts'] ?? 0);

        if ($minPosts > 0) {
            $having[] = 'post_count >= ' . $minPosts;
        }

        $lastUsedFrom = (string) ($filters['lastUsedFrom'] ?? '');

        if ($lastUsedFrom !== '') {
            $having[] = 'last_used_at >= :last_used_from';
            $params['last_used_from'] = $lastUsedFrom . ' 00:00:00';
        }

        $lastUsedTo = (string) ($filters['lastUsedTo'] ?? '');

        if ($lastUsedTo !== '') {
            $having[] = 'last_used_at <= :last_used_to';
            $params['last_used_to'] = $lastUsedTo . ' 23:59:59';
        }

        if ($having !== []) {
            $sql .= ' HAVING ' . implode(' AND ', $having);
        }

        $sql .= ' ORDER BY t.name ASC';

        $rows = $this->database->fetchAll($sql, $params);

        return array_map(
            fn (array $row): array => [
                'tag' => $this->hydrate($row),
                'postCount' => (int) $row['post_count'],
                'lastUsedAt' => $row['last_used_at'] !== null ? new DateTimeImmutable((string) $row['last_used_at']) : null,
            ],
            $rows,
        );
    }

    /**
     * Trashed tags with their assigned post count, for the admin list's
     * Trash tab — same shape as listAllWithPostCounts(), ordered
     * most-recently-trashed first so the newest arrivals surface at the
     * top, matching CategoryService's Trash tab convention.
     *
     * @return array<int, array{tag: Tag, postCount: int}>
     */
    public function listTrashedWithPostCounts(): array
    {
        $rows = $this->database->fetchAll(
            'SELECT t.*, COUNT(pt.post_id) AS post_count
               FROM ' . $this->table() . ' t
               LEFT JOIN ' . $this->postTagsTable() . ' pt ON pt.tag_id = t.id
              WHERE t.trashed_at IS NOT NULL
              GROUP BY t.id
              ORDER BY t.trashed_at DESC',
        );

        return array_map(
            fn (array $row): array => ['tag' => $this->hydrate($row), 'postCount' => (int) $row['post_count']],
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
     * Permanently deletes every currently-trashed tag via delete(), so
     * each one gets the same post_tags cleanup a single Delete
     * Permanently would — not a bare bulk DELETE.
     *
     * @return int how many tags were removed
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
     * The admin Tags list's Usage Statistics panel's "Most Used" section —
     * the $limit tags with the highest post count, ties broken
     * alphabetically. Excludes unused tags (see unusedCount()/deleteUnused()
     * for that separate concern), so a young site with few tagged posts
     * doesn't pad this list out with zero-count rows.
     *
     * @return array<int, array{tag: Tag, postCount: int}>
     */
    public function mostUsed(int $limit = 5): array
    {
        return $this->orderedByPostCount('DESC', $limit);
    }

    /**
     * The Usage Statistics panel's "Least Used" section — the inverse of
     * mostUsed(), still excluding unused (0-post) tags, which get their
     * own "Unused" count instead.
     *
     * @return array<int, array{tag: Tag, postCount: int}>
     */
    public function leastUsed(int $limit = 5): array
    {
        return $this->orderedByPostCount('ASC', $limit);
    }

    /**
     * @return array<int, array{tag: Tag, postCount: int}>
     */
    private function orderedByPostCount(string $direction, int $limit): array
    {
        $rows = $this->database->fetchAll(
            'SELECT t.*, COUNT(pt.post_id) AS post_count
               FROM ' . $this->table() . ' t
               INNER JOIN ' . $this->postTagsTable() . ' pt ON pt.tag_id = t.id
              WHERE t.trashed_at IS NULL
              GROUP BY t.id
              ORDER BY post_count ' . $direction . ', t.name ASC
              LIMIT ' . max(0, $limit),
        );

        return array_map(
            fn (array $row): array => ['tag' => $this->hydrate($row), 'postCount' => (int) $row['post_count']],
            $rows,
        );
    }

    /**
     * The Usage Statistics panel's "Unused" count — tags with zero
     * assigned posts, the same set deleteUnused() removes. A single
     * COUNT() rather than count(deleteUnused()'s id list), since this is
     * a read-only tally, not a deletion.
     */
    public function unusedCount(): int
    {
        return (int) $this->database->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->table() . ' t
                LEFT JOIN ' . $this->postTagsTable() . ' pt ON pt.tag_id = t.id
             WHERE pt.tag_id IS NULL AND t.trashed_at IS NULL',
        );
    }

    /**
     * The Usage Statistics panel's "Recently Created" section.
     *
     * @return array<int, Tag>
     */
    public function recentlyCreated(int $limit = 5): array
    {
        $rows = $this->database->fetchAll(
            'SELECT * FROM ' . $this->table() . ' WHERE trashed_at IS NULL ORDER BY created_at DESC, id DESC LIMIT ' . max(0, $limit),
        );

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * The Usage Statistics panel's "Recently Used" section — tags ordered
     * by the same derived last-used date listAllWithPostCounts() computes
     * (the newest created_at among a tag's assigned posts), newest first.
     * Unused tags have no last-used date and are excluded, same as
     * mostUsed()/leastUsed().
     *
     * @return array<int, array{tag: Tag, lastUsedAt: DateTimeImmutable}>
     */
    public function recentlyUsed(int $limit = 5): array
    {
        $rows = $this->database->fetchAll(
            'SELECT t.*, MAX(p.created_at) AS last_used_at
               FROM ' . $this->table() . ' t
               INNER JOIN ' . $this->postTagsTable() . ' pt ON pt.tag_id = t.id
               INNER JOIN ' . $this->postsTable() . ' p ON p.id = pt.post_id
              WHERE t.trashed_at IS NULL
              GROUP BY t.id
              ORDER BY last_used_at DESC, t.id DESC
              LIMIT ' . max(0, $limit),
        );

        return array_map(
            fn (array $row): array => ['tag' => $this->hydrate($row), 'lastUsedAt' => new DateTimeImmutable((string) $row['last_used_at'])],
            $rows,
        );
    }

    /**
     * Excludes trashed tags, matching CategoryService::categoriesForPost()'s
     * identical exclusion — a trashed tag shouldn't keep appearing
     * attached to a post in the editor or on the public site.
     *
     * @return array<int, Tag>
     */
    public function tagsForPost(int $postId): array
    {
        if (!array_key_exists($postId, $this->forPostCache)) {
            $this->primeForPosts([$postId]);
        }

        return $this->forPostCache[$postId] ?? [];
    }

    /**
     * Loads the tags of every post on a listing page in one query, so the
     * template's per-post tagsForPost() calls cost nothing.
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

        $byPost = $this->tagsForPosts($ids);

        foreach ($ids as $id) {
            $this->forPostCache[$id] = $byPost[$id] ?? [];
        }
    }

    /**
     * Backed by a single request-scoped GROUP BY query rather than one COUNT() per call,
     * mirroring CategoryService::postCount() — anywhere this is called once per tag in a loop
     * (a tag cloud, a list of a post's tags each showing its own count) now costs one query
     * total instead of one per tag.
     */
    public function postCount(int $tagId): int
    {
        if ($this->postCountCache === null) {
            $rows = $this->database->fetchAll(
                'SELECT tag_id, COUNT(*) AS post_count FROM ' . $this->postTagsTable() . ' GROUP BY tag_id',
            );

            $this->postCountCache = [];

            foreach ($rows as $row) {
                $this->postCountCache[(int) $row['tag_id']] = (int) $row['post_count'];
            }
        }

        return $this->postCountCache[$tagId] ?? 0;
    }

    /**
     * Replaces every tag assignment for a post with $tagNames, resolving
     * each name through findOrCreateByName().
     *
     * @param array<int, string> $tagNames
     */
    public function assignToPost(int $postId, array $tagNames): void
    {
        $seen = [];
        $names = [];

        foreach ($tagNames as $name) {
            $trimmed = trim((string) $name);

            if ($trimmed === '') {
                continue;
            }

            $key = strtolower($trimmed);

            if (isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $names[] = $trimmed;
        }

        $tagIds = array_map(fn (string $name): int => $this->findOrCreateByName($name)->id, $names);

        $this->database->transaction(function () use ($postId, $tagIds): void {
            $this->database->execute(
                'DELETE FROM ' . $this->postTagsTable() . ' WHERE post_id = :post_id',
                ['post_id' => $postId],
            );

            foreach ($tagIds as $tagId) {
                $this->database->execute(
                    'INSERT INTO ' . $this->postTagsTable() . ' (post_id, tag_id) VALUES (:post_id, :tag_id)',
                    ['post_id' => $postId, 'tag_id' => $tagId],
                );
            }
        });

        $this->postCountCache = null;
        $this->forPostCache = [];
    }

    /**
     * One query for a whole page of posts, so a list showing each post's tags costs
     * a single lookup instead of one tagsForPost() call per row. Trashed tags are
     * excluded, as in tagsForPost().
     *
     * @param array<int, int> $postIds
     * @return array<int, array<int, Tag>> tags keyed by post id, each ordered by name
     */
    public function tagsForPosts(array $postIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $postIds))));

        if ($ids === []) {
            return [];
        }

        // One named placeholder per id: real prepared statements reject a repeated name.
        $params = [];
        $placeholders = [];

        foreach ($ids as $index => $id) {
            $params['post' . $index] = $id;
            $placeholders[] = ':post' . $index;
        }

        $rows = $this->database->fetchAll(
            'SELECT t.*, pt.post_id AS assigned_post_id FROM ' . $this->table() . ' t
                INNER JOIN ' . $this->postTagsTable() . ' pt ON pt.tag_id = t.id
             WHERE pt.post_id IN (' . implode(', ', $placeholders) . ') AND t.trashed_at IS NULL
             ORDER BY t.name ASC',
            $params,
        );

        $byPost = [];

        foreach ($rows as $row) {
            $byPost[(int) $row['assigned_post_id']][] = $this->hydrate($row);
        }

        return $byPost;
    }

    /**
     * Adds tags to several posts without touching the tags they already have; a name
     * that matches no tag creates one, as when typing it into a post's own tag box.
     *
     * @param array<int, int> $postIds
     * @param array<int, string> $tagNames
     * @return int how many post/tag pairs were newly added
     */
    public function bulkAddToPosts(array $postIds, array $tagNames): int
    {
        $tagIds = array_map(fn (string $name): int => $this->findOrCreateByName($name)->id, $this->cleanNames($tagNames));
        $added = 0;

        foreach (array_unique(array_map('intval', $postIds)) as $postId) {
            foreach ($tagIds as $tagId) {
                $exists = $this->database->fetchOne(
                    'SELECT 1 FROM ' . $this->postTagsTable() . ' WHERE post_id = :post_id AND tag_id = :tag_id',
                    ['post_id' => $postId, 'tag_id' => $tagId],
                ) !== null;

                if ($exists) {
                    continue;
                }

                $this->database->execute(
                    'INSERT INTO ' . $this->postTagsTable() . ' (post_id, tag_id) VALUES (:post_id, :tag_id)',
                    ['post_id' => $postId, 'tag_id' => $tagId],
                );
                $added++;
            }
        }

        $this->invalidateCaches();

        return $added;
    }

    /**
     * Removes tags from several posts. Unlike adding, a name that matches no tag is
     * ignored rather than created, so a typo can't make a new tag just to remove it.
     *
     * @param array<int, int> $postIds
     * @param array<int, string> $tagNames
     * @return int how many post/tag pairs were removed
     */
    public function bulkRemoveFromPosts(array $postIds, array $tagNames): int
    {
        $tagIds = [];

        foreach ($this->cleanNames($tagNames) as $name) {
            $row = $this->database->fetchOne(
                'SELECT id FROM ' . $this->table() . ' WHERE LOWER(name) = LOWER(:name)',
                ['name' => $name],
            );

            if ($row !== null) {
                $tagIds[] = (int) $row['id'];
            }
        }

        $removed = 0;

        foreach (array_unique(array_map('intval', $postIds)) as $postId) {
            foreach ($tagIds as $tagId) {
                $removed += $this->database->execute(
                    'DELETE FROM ' . $this->postTagsTable() . ' WHERE post_id = :post_id AND tag_id = :tag_id',
                    ['post_id' => $postId, 'tag_id' => $tagId],
                );
            }
        }

        $this->invalidateCaches();

        return $removed;
    }

    /**
     * Trims, drops blanks and de-duplicates case-insensitively, keeping the first spelling.
     *
     * @param array<int, string> $tagNames
     * @return array<int, string>
     */
    private function cleanNames(array $tagNames): array
    {
        $seen = [];
        $names = [];

        foreach ($tagNames as $name) {
            $trimmed = trim((string) $name);
            $key = strtolower($trimmed);

            if ($trimmed === '' || isset($seen[$key])) {
                continue;
            }

            $seen[$key] = true;
            $names[] = $trimmed;
        }

        return $names;
    }

    /**
     * Clears every request-scoped cache — called by any method that changes a tag's stored
     * fields or its post assignments, so the next findById()/postCount() call reflects the
     * change instead of serving a stale memoized value. Mirrors
     * CategoryService::invalidateCaches().
     */
    private function invalidateCaches(): void
    {
        $this->byIdCache = [];
        $this->postCountCache = null;
        $this->forPostCache = [];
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

        return $slug === '' ? 'tag' : $slug;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): Tag
    {
        return new Tag(
            id: (int) $row['id'],
            name: (string) $row['name'],
            slug: (string) $row['slug'],
            description: (string) ($row['description'] ?? ''),
            createdAt: new DateTimeImmutable((string) $row['created_at']),
            updatedAt: new DateTimeImmutable((string) $row['updated_at']),
            trashedAt: isset($row['trashed_at']) ? new DateTimeImmutable((string) $row['trashed_at']) : null,
        );
    }

    private function table(): string
    {
        return $this->tablePrefix . 'tags';
    }

    private function postTagsTable(): string
    {
        return $this->tablePrefix . 'post_tags';
    }

    private function postsTable(): string
    {
        return $this->tablePrefix . 'posts';
    }
}
