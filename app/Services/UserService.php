<?php

/**
 * User lookup, credential verification, and account creation.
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

use LumoraPress\Core\Database\Database;
use LumoraPress\Core\Hooks\HookManager;
use LumoraPress\Models\ContentFormat;
use LumoraPress\Models\SidebarMode;
use LumoraPress\Models\ThemePreference;
use LumoraPress\Models\User;
use LumoraPress\Models\UserRole;

/**
 * User lookup, credential verification, and account creation. All queries
 * are parameterized; passwords are always handled via password_hash()/
 * password_verify().
 */
final class UserService
{
    /**
     * Per-request memoization for findById() — an archive/index render
     * calls the_author_link() once per post, and the same author id
     * typically repeats. Every write method below that can change a
     * cached row must evict it.
     *
     * @var array<int, User|null>
     */
    private array $findByIdCache = [];

    /**
     * authorSlugMap()'s result. It reads every user, and a listing asks for an
     * author link on every post.
     *
     * @var array<int, string>|null
     */
    private ?array $authorSlugCache = null;

    public function __construct(
        private readonly Database $database,
        private readonly string $tablePrefix,
        private readonly ?HookManager $hooks = null,
    ) {
    }

    public function findById(int $id): ?User
    {
        if (array_key_exists($id, $this->findByIdCache)) {
            return $this->findByIdCache[$id];
        }

        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . ' WHERE id = :id',
            ['id' => $id],
        );

        return $this->findByIdCache[$id] = ($row === null ? null : $this->hydrate($row));
    }

    /**
     * Fills findById()'s cache for every author on a listing page in one query.
     *
     * @param array<int, int> $ids
     */
    public function primeFindById(array $ids): void
    {
        $ids = array_values(array_diff(
            array_unique(array_filter(array_map('intval', $ids))),
            array_keys($this->findByIdCache),
        ));

        if ($ids === []) {
            return;
        }

        // One named placeholder per id: real prepared statements reject a repeated name.
        $params = [];
        $placeholders = [];

        foreach ($ids as $index => $id) {
            $params['id' . $index] = $id;
            $placeholders[] = ':id' . $index;
            $this->findByIdCache[$id] = null;
        }

        foreach ($this->database->fetchAll('SELECT * FROM ' . $this->table() . ' WHERE id IN (' . implode(', ', $placeholders) . ')', $params) as $row) {
            $user = $this->hydrate($row);
            $this->findByIdCache[$user->id] = $user;
        }
    }

    /**
     * Called by every write to a user row. The slug map goes too, since a
     * changed display name or a trashed user can change other authors' slugs.
     */
    private function forget(int $id): void
    {
        unset($this->findByIdCache[$id]);
        $this->authorSlugCache = null;
    }

    /**
     * Roles of the given accounts that hold $capability, in one query, so a list of comments can
     * flag its staff without a lookup per row. Accounts that don't exist or lack the capability
     * are simply absent from the result.
     *
     * @param array<int, int|null> $userIds
     * @return array<int, UserRole> user id => role
     */
    public function rolesWithCapability(array $userIds, string $capability): array
    {
        $ids = array_values(array_unique(array_filter($userIds, static fn (?int $id): bool => $id !== null && $id > 0)));

        if ($ids === []) {
            return [];
        }

        // One named placeholder per id: real prepared statements reject a repeated name.
        $params = [];
        $placeholders = [];

        foreach ($ids as $index => $id) {
            $params['id' . $index] = $id;
            $placeholders[] = ':id' . $index;
        }

        $rows = $this->database->fetchAll(
            'SELECT id, role FROM ' . $this->table() . ' WHERE id IN (' . implode(', ', $placeholders) . ')',
            $params,
        );
        $roles = [];

        foreach ($rows as $row) {
            $role = UserRole::tryFrom((string) $row['role']);

            if ($role !== null && $role->can($capability)) {
                $roles[(int) $row['id']] = $role;
            }
        }

        return $roles;
    }

    public function findByUsername(string $username): ?User
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . ' WHERE username = :username',
            ['username' => $username],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . ' WHERE LOWER(email) = LOWER(:email)',
            ['email' => $email],
        );

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * Public author archives (`/author/{slug}`) — there's no dedicated
     * `slug` column on users, so this slugifies every display name and
     * compares against $slug rather than adding a new schema column.
     * Fine at the scale of a typical blog's author list.
     *
     * Deliberately built from displayName, never username: username is
     * also a valid login identifier (see verifyCredentials()), so every
     * post/page permalink and author archive URL would otherwise publish
     * half of a working login credential for anyone visiting the site.
     */
    public function findByAuthorSlug(string $slug): ?User
    {
        $userId = array_search($slug, $this->authorSlugMap(), true);

        return $userId === false ? null : $this->findById((int) $userId);
    }

    /**
     * The URL-safe slug for $user's author archive — see
     * findByAuthorSlug()'s docblock for why this is computed rather than
     * stored, and why it's built from displayName rather than username.
     */
    public function authorSlug(User $user): string
    {
        return $this->authorSlugMap()[$user->id] ?? $this->slugify($user->displayName);
    }

    /**
     * Deduplicated displayName => slug assignment for every non-trashed
     * user, ordered by id so a slug collision (two authors sharing a
     * display name, e.g. "Admin"/"Admin") always resolves the same way
     * regardless of either account's later username/displayName edits —
     * the earlier-created account keeps the bare slug, later ones get
     * "-2", "-3", etc., the same convention CategoryService's/PostService's
     * own generateUniqueSlug() already use for stored slugs.
     *
     * @return array<int, string> userId => author slug
     */
    private function authorSlugMap(): array
    {
        return $this->authorSlugCache ??= $this->buildAuthorSlugMap();
    }

    /**
     * @return array<int, string>
     */
    private function buildAuthorSlugMap(): array
    {
        $users = $this->listAll();
        usort($users, static fn (User $left, User $right): int => $left->id <=> $right->id);

        $seen = [];
        $map = [];

        foreach ($users as $user) {
            $base = $this->slugify($user->displayName);
            $slug = $base;
            $suffix = 2;

            while (isset($seen[$slug])) {
                $slug = $base . '-' . $suffix;
                $suffix++;
            }

            $seen[$slug] = true;
            $map[$user->id] = $slug;
        }

        return $map;
    }

    private function slugify(string $value): string
    {
        $slug = strtolower(trim($value));
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug) ?? '';
        $slug = trim($slug, '-');

        return $slug === '' ? 'user' : $slug;
    }

    public function usernameOrEmailExists(string $username, string $email): bool
    {
        $row = $this->database->fetchOne(
            'SELECT id FROM ' . $this->table() . ' WHERE username = :username OR email = :email',
            ['username' => $username, 'email' => $email],
        );

        return $row !== null;
    }

    /**
     * Same check as usernameOrEmailExists(), but excluding $excludeId — for
     * validating an edit form, where the user's own current username/email
     * must not collide with itself.
     */
    public function usernameOrEmailExistsForOther(int $excludeId, string $username, string $email): bool
    {
        $row = $this->database->fetchOne(
            'SELECT id FROM ' . $this->table() . '
                WHERE (username = :username OR email = :email) AND id != :exclude_id',
            ['username' => $username, 'email' => $email, 'exclude_id' => $excludeId],
        );

        return $row !== null;
    }

    /**
     * Obviously guessable usernames for the highest-value role. Not
     * applied to Editor/Author/Contributor, where a guessable login
     * username is a smaller blast radius than for Administrator.
     */
    private const GUESSABLE_ADMINISTRATOR_USERNAMES = ['admin', 'administrator', 'root', 'webmaster', 'superuser', 'owner'];

    /**
     * A post's public byline, author archive slug and a signed-in
     * commenter's name are all the account's Display Name, so an identical
     * login username and Display Name publishes half of the account's
     * credentials. The installer and Add/Edit User screen reject it with an
     * error; create()/update() additionally replace it with a neutral name
     * rather than throwing, so an importer or generator never aborts a
     * whole batch over one account.
     */
    public static function usernameMatchesDisplayName(string $username, string $displayName): bool
    {
        return mb_strtolower(trim($username)) === mb_strtolower(trim($displayName));
    }

    /**
     * The name an account gets when no usable Display Name was supplied.
     * Built from the id so it can never be derived from the login.
     */
    public static function neutralDisplayName(int $userId): string
    {
        return 'Member ' . $userId;
    }

    /**
     * $displayName when it is safe to publish, otherwise null.
     */
    private static function publishableDisplayName(?string $displayName, string $username): ?string
    {
        $name = trim((string) $displayName);

        return $name === '' || self::usernameMatchesDisplayName($username, $name) ? null : $name;
    }

    public static function isGuessableAdministratorUsername(string $username): bool
    {
        return in_array(mb_strtolower(trim($username)), self::GUESSABLE_ADMINISTRATOR_USERNAMES, true);
    }

    /**
     * Made lazily with the running PHP's default cost, so its verify time tracks real hashes
     * instead of a cost frozen into a constant.
     */
    private static function decoyHash(): string
    {
        static $hash = null;

        return $hash ??= password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
    }

    public function verifyCredentials(string $usernameOrEmail, string $password): ?User
    {
        $row = $this->database->fetchOne(
            'SELECT * FROM ' . $this->table() . '
                WHERE (username = :identity1 OR email = :identity2) AND trashed_at IS NULL',
            ['identity1' => $usernameOrEmail, 'identity2' => $usernameOrEmail],
        );

        if ($row === null) {
            // Hash against a throwaway so an unknown username costs the same time as a wrong
            // password; an instant reply would tell an attacker which usernames exist.
            password_verify($password, self::decoyHash());

            return null;
        }

        if (!password_verify($password, $row['password_hash'])) {
            return null;
        }

        if (password_needs_rehash($row['password_hash'], PASSWORD_DEFAULT)) {
            $this->database->execute(
                'UPDATE ' . $this->table() . ' SET password_hash = :hash WHERE id = :id',
                ['hash' => password_hash($password, PASSWORD_DEFAULT), 'id' => $row['id']],
            );
        }

        return $this->hydrate($row);
    }

    /**
     * $registeredAt lets a bulk importer (e.g. a WordPress import)
     * preserve a source account's original registration date instead of
     * always stamping "now" — every other caller leaves it null.
     *
     * $registrationSource records how the account came to exist ('admin', 'signup', or
     * 'import') so sign-up accounts can be told apart later.
     */
    public function create(
        string $username,
        string $email,
        string $password,
        UserRole $role,
        ?string $displayName = null,
        ?\DateTimeImmutable $registeredAt = null,
        string $registrationSource = 'admin',
    ): User {
        return $this->createFromPasswordHash($username, $email, password_hash($password, PASSWORD_DEFAULT), $role, $displayName, $registeredAt, $registrationSource);
    }

    /**
     * For a sign-up, where the password was hashed when the form was submitted and the
     * account is only created once the email is confirmed, so the plain password is never
     * kept in between.
     */
    public function createFromPasswordHash(
        string $username,
        string $email,
        string $passwordHash,
        UserRole $role,
        ?string $displayName = null,
        ?\DateTimeImmutable $registeredAt = null,
        string $registrationSource = 'admin',
    ): User {
        $publishable = self::publishableDisplayName($displayName, $username);

        // The neutral name needs the new row's id, so a placeholder that
        // is itself safe to publish covers the gap between the two statements.
        $id = $this->database->insertGetId(
            'INSERT INTO ' . $this->table() . '
                (username, email, password_hash, display_name, role, created_at, registration_source)
             VALUES (:username, :email, :password_hash, :display_name, :role, :created_at, :registration_source)',
            [
                'username' => $username,
                'email' => $email,
                'password_hash' => $passwordHash,
                'display_name' => $publishable ?? 'Member',
                'role' => $role->value,
                'created_at' => ($registeredAt ?? new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                'registration_source' => in_array($registrationSource, ['admin', 'signup', 'import'], true) ? $registrationSource : 'admin',
            ],
        );
        $this->authorSlugCache = null;

        if ($publishable === null) {
            $this->database->execute(
                'UPDATE ' . $this->table() . ' SET display_name = :display_name WHERE id = :id',
                ['display_name' => self::neutralDisplayName((int) $id), 'id' => $id],
            );
        }

        $user = $this->findById((int) $id);

        if ($user === null) {
            throw new \RuntimeException('Failed to load the user that was just created.');
        }

        return $user;
    }

    public function update(int $id, string $username, string $email, UserRole $role, ?string $displayName = null): User
    {
        $existing = $this->findById($id);

        if ($existing === null) {
            throw new \RuntimeException("User {$id} does not exist.");
        }

        // A blank or login-matching name keeps the stored one when that is
        // still safe against the (possibly renamed) username.
        $resolvedName = self::publishableDisplayName($displayName, $username)
            ?? self::publishableDisplayName($existing->displayName, $username)
            ?? self::neutralDisplayName($id);

        $this->database->execute(
            'UPDATE ' . $this->table() . '
                SET username = :username, email = :email, display_name = :display_name, role = :role
              WHERE id = :id',
            [
                'username' => $username,
                'email' => $email,
                'display_name' => $resolvedName,
                'role' => $role->value,
                'id' => $id,
            ],
        );

        $this->forget($id);
        $user = $this->findById($id);

        if ($user === null) {
            throw new \RuntimeException('Failed to load the user that was just updated.');
        }

        // The display name and role appear in bylines and author archives.
        $this->hooks?->doAction('user_saved', $user);

        return $user;
    }

    public function changePassword(int $id, string $newPassword): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET password_hash = :hash WHERE id = :id',
            ['hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'id' => $id],
        );

        $this->forget($id);
    }

    /**
     * $format = null means "use the site default editor" (the profile
     * page's "Use site default" option) — stored as SQL NULL,
     * not an empty string, so it's unambiguous from "never set."
     */
    public function updateEditorPreference(int $id, ?ContentFormat $format): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET preferred_editor = :preferred_editor WHERE id = :id',
            ['preferred_editor' => $format?->value, 'id' => $id],
        );

        $this->forget($id);
    }

    /**
     * Unlike updateEditorPreference(), $preference is never null — Auto
     * (follow the OS/browser setting) is itself a stored value here,
     * since there's no site-wide theme setting to defer to.
     */
    public function updateThemePreference(int $id, ThemePreference $preference): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET theme_preference = :theme_preference WHERE id = :id',
            ['theme_preference' => $preference->value, 'id' => $id],
        );

        $this->forget($id);
    }

    public function updateSidebarMode(int $id, SidebarMode $mode): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET sidebar_mode = :sidebar_mode WHERE id = :id',
            ['sidebar_mode' => $mode->value, 'id' => $id],
        );

        $this->forget($id);
    }

    /**
     * The saved item order/collapse state for a sortable.js group, for
     * the given screen type. An empty 'order' means "nothing saved
     * yet" — the caller falls back to its own built-in default item list.
     *
     * @return array{order: array<int, string>, collapsed: array<int, string>}
     */
    public function getEditorLayoutPreferences(int $id, string $screenType): array
    {
        $user = $this->findById($id);
        $decoded = json_decode($user->editorLayoutPreferences ?? '{}', true);
        $forScreen = is_array($decoded) ? ($decoded[$screenType] ?? null) : null;

        return [
            'order' => is_array($forScreen['order'] ?? null) ? array_values(array_map('strval', $forScreen['order'])) : [],
            'collapsed' => is_array($forScreen['collapsed'] ?? null) ? array_values(array_map('strval', $forScreen['collapsed'])) : [],
        ];
    }

    /**
     * Persists $order/$collapsed for one screen type without disturbing
     * the other's saved state — the column holds both under one JSON
     * blob, so this is a read-modify-write.
     *
     * @param array<int, string> $order
     * @param array<int, string> $collapsed
     */
    public function updateEditorLayoutPreferences(int $id, string $screenType, array $order, array $collapsed): void
    {
        $user = $this->findById($id);
        $decoded = json_decode($user->editorLayoutPreferences ?? '{}', true);

        if (!is_array($decoded)) {
            $decoded = [];
        }

        $decoded[$screenType] = ['order' => array_values($order), 'collapsed' => array_values($collapsed)];

        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET editor_layout_preferences = :editor_layout_preferences WHERE id = :id',
            ['editor_layout_preferences' => json_encode($decoded), 'id' => $id],
        );

        $this->forget($id);
    }

    /**
     * This user's saved Grid/List view-mode choice for the given admin
     * list screen, falling back to $default when nothing has been saved
     * for that screen yet.
     */
    public function getListViewMode(int $id, string $screenType, string $default = 'grid'): string
    {
        $user = $this->findById($id);
        $decoded = json_decode($user->listViewPreferences ?? '{}', true);
        $forScreen = is_array($decoded) ? ($decoded[$screenType] ?? null) : null;

        if ($forScreen === 'list' || $forScreen === 'grid') {
            return $forScreen;
        }

        return $default === 'list' ? 'list' : 'grid';
    }

    /**
     * Persists $mode for one screen type without disturbing another
     * screen's saved choice — same read-modify-write shape as updateEditorLayoutPreferences().
     */
    public function setListViewMode(int $id, string $screenType, string $mode): void
    {
        $mode = $mode === 'list' ? 'list' : 'grid';
        $user = $this->findById($id);
        $decoded = json_decode($user->listViewPreferences ?? '{}', true);

        if (!is_array($decoded)) {
            $decoded = [];
        }

        $decoded[$screenType] = $mode;

        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET list_view_preferences = :list_view_preferences WHERE id = :id',
            ['list_view_preferences' => json_encode($decoded), 'id' => $id],
        );

        $this->forget($id);
    }

    /**
     * The Media Manager folder ids this user currently has collapsed in
     * the sidebar tree — everything else defaults to expanded, so a user
     * who's never touched a toggle sees every folder open.
     *
     * @return array<int, int>
     */
    public function getCollapsedMediaFolders(int $id): array
    {
        $user = $this->findById($id);
        $decoded = json_decode($user->folderTreeState ?? '[]', true);

        return is_array($decoded) ? array_values(array_map('intval', $decoded)) : [];
    }

    /**
     * @param array<int, int> $collapsedFolderIds
     */
    public function setCollapsedMediaFolders(int $id, array $collapsedFolderIds): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET folder_tree_state = :folder_tree_state WHERE id = :id',
            ['folder_tree_state' => json_encode(array_values(array_unique(array_map('intval', $collapsedFolderIds)))), 'id' => $id],
        );

        $this->forget($id);
    }

    /**
     * The folders this user pinned, in the order they pinned them. Ids
     * missing from $existingFolderIds (a folder deleted since) are dropped
     * so the sidebar never links to one; the stored list is cleaned up on
     * the next pin or unpin.
     *
     * @param array<int, int> $existingFolderIds
     * @return array<int, int>
     */
    public function getPinnedMediaFolders(int $id, array $existingFolderIds): array
    {
        $user = $this->findById($id);
        $decoded = json_decode($user->pinnedMediaFolders ?? '[]', true);

        if (!is_array($decoded)) {
            return [];
        }

        return array_values(array_intersect(array_unique(array_map('intval', $decoded)), $existingFolderIds));
    }

    /**
     * Pinning an already-pinned folder keeps its position. Returns the
     * resulting list.
     *
     * @param array<int, int> $existingFolderIds
     * @return array<int, int>
     */
    public function setMediaFolderPinned(int $id, int $folderId, bool $pinned, array $existingFolderIds): array
    {
        $pinnedIds = $this->getPinnedMediaFolders($id, $existingFolderIds);

        if ($pinned && in_array($folderId, $existingFolderIds, true) && !in_array($folderId, $pinnedIds, true)) {
            $pinnedIds[] = $folderId;
        } elseif (!$pinned) {
            $pinnedIds = array_values(array_diff($pinnedIds, [$folderId]));
        }

        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET pinned_media_folders = :pinned_media_folders WHERE id = :id',
            ['pinned_media_folders' => json_encode($pinnedIds), 'id' => $id],
        );

        $this->forget($id);

        return $pinnedIds;
    }

    /**
     * This user's most recently inserted emoji, newest first — backs the
     * Emoji Picker's "Recently used" category. Mirrors
     * getCollapsedMediaFolders()'s identical flat-JSON-array-column
     * shape (no per-screen-type keying needed, unlike
     * getEditorLayoutPreferences()/getListViewMode() — there is only one
     * "recently used emoji" list per user, not one per screen).
     *
     * @return array<int, string>
     */
    public function getRecentEmoji(int $id): array
    {
        $user = $this->findById($id);
        $decoded = json_decode($user->recentEmoji ?? '[]', true);

        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }

    /**
     * Moves $emoji to the front of the recently-used list (adding it if
     * new), trimmed to $limit entries. Returns the updated list so the
     * caller (the AJAX sub-action dispatched from posts/new.php etc.)
     * can hand it straight back to the picker without a second read.
     *
     * @return array<int, string>
     */
    public function addRecentEmoji(int $id, string $emoji, int $limit): array
    {
        $updated = array_slice(
            array_values(array_unique(array_merge([$emoji], $this->getRecentEmoji($id)))),
            0,
            max(0, $limit),
        );

        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET recent_emoji = :recent_emoji WHERE id = :id',
            ['recent_emoji' => json_encode($updated), 'id' => $id],
        );

        $this->forget($id);

        return $updated;
    }

    /**
     * The user's own recent site searches, newest first — same flat JSON
     * list column shape as getRecentEmoji().
     *
     * @return list<string>
     */
    public function getRecentSearches(int $id): array
    {
        $decoded = json_decode($this->findById($id)->recentSearches ?? '[]', true);

        return is_array($decoded) ? array_values(array_map('strval', $decoded)) : [];
    }

    /**
     * Moves $query to the front of the user's recent searches (matching an
     * earlier entry case-insensitively), trimmed to $limit entries.
     *
     * @return list<string>
     */
    public function addRecentSearch(int $id, string $query, int $limit): array
    {
        $query = trim($query);

        if ($query === '') {
            return $this->getRecentSearches($id);
        }

        $others = array_filter(
            $this->getRecentSearches($id),
            static fn (string $previous): bool => mb_strtolower($previous) !== mb_strtolower($query),
        );

        return $this->saveRecentSearches($id, array_slice([$query, ...$others], 0, max(0, $limit)));
    }

    public function clearRecentSearches(int $id): void
    {
        $this->saveRecentSearches($id, []);
    }

    /**
     * @param list<string> $searches
     * @return list<string>
     */
    private function saveRecentSearches(int $id, array $searches): array
    {
        $searches = array_values($searches);

        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET recent_searches = :recent_searches WHERE id = :id',
            ['recent_searches' => $searches === [] ? null : json_encode($searches, JSON_UNESCAPED_UNICODE), 'id' => $id],
        );

        $this->forget($id);

        return $searches;
    }

    public function delete(int $id): bool
    {
        $deleted = $this->database->execute('DELETE FROM ' . $this->table() . ' WHERE id = :id', ['id' => $id]) > 0;

        $this->forget($id);

        if ($deleted) {
            $this->hooks?->doAction('user_deleted', $id);
        }

        return $deleted;
    }

    /**
     * Soft-deletes a user: sets trashed_at rather than removing the row.
     * A trashed user cannot authenticate (see verifyCredentials()) and is
     * excluded from listAll()/paginateForAdmin() by default, but remains
     * fully recoverable via restore() until it's permanently removed with
     * delete().
     */
    public function trash(int $id): bool
    {
        $trashed = $this->database->execute(
            'UPDATE ' . $this->table() . ' SET trashed_at = :trashed_at WHERE id = :id',
            ['trashed_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        ) > 0;

        $this->forget($id);

        if ($trashed) {
            $this->hooks?->doAction('user_deleted', $id);
        }

        return $trashed;
    }

    public function restore(int $id): bool
    {
        $restored = $this->database->execute(
            'UPDATE ' . $this->table() . ' SET trashed_at = NULL WHERE id = :id',
            ['id' => $id],
        ) > 0;

        $this->forget($id);

        if ($restored) {
            $this->hooks?->doAction('user_saved', $this->findById($id));
        }

        return $restored;
    }

    public function countTrashed(): int
    {
        return (int) $this->database->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE trashed_at IS NOT NULL',
        );
    }

    /**
     * Total registered (non-trashed) user count — backs the Statistics
     * widget's user count, mirroring listAll()'s own
     * $includeTrashed default of excluding trashed accounts.
     */
    public function countAll(bool $includeTrashed = false): int
    {
        $sql = 'SELECT COUNT(*) FROM ' . $this->table();

        if (!$includeTrashed) {
            $sql .= ' WHERE trashed_at IS NULL';
        }

        return (int) $this->database->fetchColumn($sql);
    }

    /**
     * @return array<int, User>
     */
    public function listAll(bool $includeTrashed = false): array
    {
        $sql = 'SELECT * FROM ' . $this->table();

        if (!$includeTrashed) {
            $sql .= ' WHERE trashed_at IS NULL';
        }

        $rows = $this->database->fetchAll($sql . ' ORDER BY username ASC');

        return array_map($this->hydrate(...), $rows);
    }

    /**
     * Search/filter/paginate for the admin Users screen, mirroring PostService's shape.
     * $trashedOnly toggles between the normal list and Trash view; there is no "both" mode.
     * Uses three distinct LIKE placeholders rather than one reused, since MySQL's native
     * prepare protocol rejects a repeated named placeholder.
     *
     * @return array{users: array<int, User>, total: int, page: int, perPage: int, totalPages: int}
     */
    public function paginateForAdmin(
        int $page = 1,
        int $perPage = 20,
        ?UserRole $roleFilter = null,
        string $term = '',
        bool $trashedOnly = false,
        ?string $sourceFilter = null,
    ): array {
        $page = max(1, $page);
        $perPage = max(1, $perPage);

        $conditions = [$trashedOnly ? 'trashed_at IS NOT NULL' : 'trashed_at IS NULL'];
        $params = [];

        if ($sourceFilter !== null) {
            $conditions[] = 'registration_source = :source';
            $params['source'] = $sourceFilter;
        }

        if ($roleFilter !== null) {
            $conditions[] = 'role = :role';
            $params['role'] = $roleFilter->value;
        }

        if ($term !== '') {
            $conditions[] = '(username LIKE :term OR email LIKE :term2 OR display_name LIKE :term3)';
            $params['term'] = '%' . $term . '%';
            $params['term2'] = '%' . $term . '%';
            $params['term3'] = '%' . $term . '%';
        }

        $where = 'WHERE ' . implode(' AND ', $conditions);

        $total = (int) $this->database->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->table() . " {$where}",
            $params,
        );

        $offset = ($page - 1) * $perPage;

        $rows = $this->database->fetchAll(
            'SELECT * FROM ' . $this->table() . " {$where} ORDER BY username ASC LIMIT {$perPage} OFFSET {$offset}",
            $params,
        );

        return [
            'users' => array_map($this->hydrate(...), $rows),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => (int) max(1, ceil($total / $perPage)),
        ];
    }

    public function updateAvatar(int $id, ?int $mediaId): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET avatar_media_id = :avatar_media_id WHERE id = :id',
            ['avatar_media_id' => $mediaId, 'id' => $id],
        );

        $this->forget($id);
        $this->hooks?->doAction('user_saved', $this->findById($id));
    }

    /**
     * The default avatar for a user with no uploaded avatar_media_id.
     * Gravatar's newer avatar API accepts a SHA256 hash of the lowercased,
     * trimmed email address (alongside its legacy MD5 form, which this
     * project avoids per its own "never MD5" rule even outside a password
     * context). `d=mp` falls back to a generic silhouette ("mystery
     * person") for any email with no registered Gravatar, so this never
     * needs a null-check at the call site.
     */
    public function gravatarUrl(string $email, int $size = 96): string
    {
        $hash = hash('sha256', strtolower(trim($email)));

        return 'https://www.gravatar.com/avatar/' . $hash . '?s=' . $size . '&d=mp';
    }

    /**
     * Used to guard against removing the last remaining Administrator,
     * whether by deletion or by demoting their role.
     */
    public function countByRole(UserRole $role): int
    {
        return (int) $this->database->fetchColumn(
            'SELECT COUNT(*) FROM ' . $this->table() . ' WHERE role = :role',
            ['role' => $role->value],
        );
    }

    /**
     * Stamps $id as active right now — called once per authenticated admin
     * request (see admin/index.php). This is the only source of "who's
     * currently active" data in the application (there is no DB-backed
     * session table — see SessionManager's docblock), so it deliberately
     * tracks the coarsest signal that's actually available: the last time
     * this user's session was seen making an admin request, not a live
     * connection count.
     */
    public function touchLastActive(int $id): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET last_active_at = :last_active_at WHERE id = :id',
            ['last_active_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => $id],
        );

        $this->forget($id);
    }

    /**
     * Display names of other users (never $excludeUserId, so an
     * administrator starting an update never sees a warning about their
     * own session) stamped active within the last $withinSeconds — used by
     * UpdateService's "Warn about active users" pre-update check.
     *
     * @return array<int, string>
     */
    public function activeUsernamesExcluding(int $excludeUserId, int $withinSeconds): array
    {
        $since = (new \DateTimeImmutable())->modify('-' . max(0, $withinSeconds) . ' seconds')->format('Y-m-d H:i:s');

        $rows = $this->database->fetchAll(
            'SELECT display_name FROM ' . $this->table() . '
                WHERE id != :exclude_id AND trashed_at IS NULL AND last_active_at IS NOT NULL AND last_active_at >= :since
             ORDER BY last_active_at DESC',
            ['exclude_id' => $excludeUserId, 'since' => $since],
        );

        return array_map(static fn (array $row): string => (string) $row['display_name'], $rows);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): User
    {
        return new User(
            id: (int) $row['id'],
            username: (string) $row['username'],
            email: (string) $row['email'],
            displayName: trim((string) ($row['display_name'] ?? '')) !== ''
                ? (string) $row['display_name']
                : self::neutralDisplayName((int) $row['id']),
            role: UserRole::from((string) $row['role']),
            preferredEditor: isset($row['preferred_editor'])
                ? ContentFormat::tryFrom((string) $row['preferred_editor'])
                : null,
            trashedAt: isset($row['trashed_at']) ? new \DateTimeImmutable((string) $row['trashed_at']) : null,
            avatarMediaId: isset($row['avatar_media_id']) ? (int) $row['avatar_media_id'] : null,
            editorLayoutPreferences: isset($row['editor_layout_preferences']) ? (string) $row['editor_layout_preferences'] : null,
            themePreference: isset($row['theme_preference'])
                ? (ThemePreference::tryFrom((string) $row['theme_preference']) ?? ThemePreference::Auto)
                : ThemePreference::Auto,
            listViewPreferences: isset($row['list_view_preferences']) ? (string) $row['list_view_preferences'] : null,
            folderTreeState: isset($row['folder_tree_state']) ? (string) $row['folder_tree_state'] : null,
            recentEmoji: isset($row['recent_emoji']) ? (string) $row['recent_emoji'] : null,
            recentSearches: isset($row['recent_searches']) ? (string) $row['recent_searches'] : null,
            createdAt: isset($row['created_at']) ? new \DateTimeImmutable((string) $row['created_at']) : null,
            registrationSource: isset($row['registration_source']) ? (string) $row['registration_source'] : 'admin',
            sidebarMode: isset($row['sidebar_mode']) ? SidebarMode::tryFrom((string) $row['sidebar_mode']) : null,
            pinnedMediaFolders: isset($row['pinned_media_folders']) ? (string) $row['pinned_media_folders'] : null,
        );
    }

    private function table(): string
    {
        return $this->tablePrefix . 'users';
    }
}
