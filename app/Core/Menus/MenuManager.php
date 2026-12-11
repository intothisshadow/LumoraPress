<?php

/**
 * Navigation menu locations and named, reusable menus (LP-049), assignable to any theme-registered location.
 *
 * @package LumoraPress
 * @subpackage Menus
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Menus;

/**
 * Navigation menu locations (theme-registered via registerLocation()) and
 * named, reusable menus (admin-managed) assignable to any location.
 *
 * assign()/items()/hasItems() predate named menus and assign items
 * directly to a location with no menu entity in between — kept as a
 * simpler way for a theme/plugin to wire up a location without the admin
 * UI. items()/hasItems() prefer an assigned named menu, falling back to
 * a direct assign()-populated location only if none is assigned.
 */
final class MenuManager
{
    /** @var array<string, string> */
    private array $locations = [];

    /** @var array<string, array<int, array{label: string, url: string, target: string}>> */
    private array $assignments = [];

    /** @var array<string, array{name: string, items: array<int, array<string, mixed>>}> */
    private array $menus = [];

    /** @var array<string, string> location slug => menu id */
    private array $locationAssignments = [];

    /** @var array<string, array{label: string, source: callable}> */
    private array $itemTypes = [];

    public function registerLocation(string $slug, string $label): void
    {
        $this->locations[$slug] = $label;
    }

    /**
     * @return array<string, string>
     */
    public function locations(): array
    {
        return $this->locations;
    }

    /**
     * @param array<int, array{label: string, url: string, target?: string}> $items
     */
    public function assign(string $location, array $items): void
    {
        $this->assignments[$location] = array_map(
            static fn (array $item): array => [
                'label' => $item['label'],
                'url' => $item['url'],
                'target' => $item['target'] ?? '_self',
            ],
            $items,
        );
    }

    /**
     * Adds a panel of selectable items (a plugin's own content, say) to the
     * admin Menus screen's "Add Menu Items" column. $source is called when
     * the screen renders and when items are added, and returns the choices:
     * each an array with 'id', 'label', 'url', and optionally 'depth' for
     * indenting. The chosen items are stored as plain label + URL, the same
     * as core's Pages/Posts/Categories/Tags panels.
     */
    public function registerItemType(string $type, string $label, callable $source): void
    {
        if (preg_match('/^[a-z0-9_-]{1,40}$/', $type) !== 1) {
            throw new \InvalidArgumentException('Menu item type ids must be 1-40 lowercase letters, digits, hyphens, or underscores.');
        }

        $this->itemTypes[$type] = ['label' => $label, 'source' => $source];
    }

    /**
     * @return array<string, array{label: string, source: callable}>
     */
    public function itemTypes(): array
    {
        return $this->itemTypes;
    }

    /**
     * A registered type's current choices, normalized; a malformed entry
     * from a plugin's source is skipped rather than breaking the screen.
     *
     * @return array<int, array{id: string, label: string, url: string, depth: int}>
     */
    public function itemTypeOptions(string $type): array
    {
        if (!isset($this->itemTypes[$type])) {
            return [];
        }

        $options = [];

        foreach ((array) ($this->itemTypes[$type]['source'])() as $option) {
            if (!is_array($option) || !isset($option['id'], $option['label'], $option['url'])) {
                continue;
            }

            $options[] = [
                'id' => (string) $option['id'],
                'label' => (string) $option['label'],
                'url' => (string) $option['url'],
                'depth' => max(0, (int) ($option['depth'] ?? 0)),
            ];
        }

        return $options;
    }

    public function createMenu(string $name, ?string $id = null): string
    {
        $id = $id === null ? self::generateId() : self::menuId($id);
        $this->menus[$id] = ['name' => $name, 'items' => []];

        return $id;
    }

    public function renameMenu(string $id, string $name): void
    {
        if (isset($this->menus[$id])) {
            $this->menus[$id]['name'] = $name;
        }
    }

    public function deleteMenu(string $id): void
    {
        unset($this->menus[$id]);

        $this->locationAssignments = array_filter(
            $this->locationAssignments,
            static fn (string $menuId): bool => $menuId !== $id,
        );
    }

    /**
     * @return string|null the new menu's id, or null if $id doesn't exist
     */
    public function duplicateMenu(string $id, string $newName): ?string
    {
        if (!isset($this->menus[$id])) {
            return null;
        }

        // Every copied item gets a new id, so parent references must follow
        // or each nested item would point at a parent outside this menu.
        $newIds = [];

        foreach ($this->menus[$id]['items'] as $item) {
            $newIds[$item['id']] = self::generateId();
        }

        $newId = self::generateId();
        $this->menus[$newId] = [
            'name' => $newName,
            'items' => array_map(
                static fn (array $item): array => [
                    ...$item,
                    'id' => $newIds[$item['id']],
                    'parentId' => $item['parentId'] !== null ? ($newIds[$item['parentId']] ?? null) : null,
                ],
                $this->menus[$id]['items'],
            ),
        ];

        return $newId;
    }

    /**
     * @return array<string, array{name: string, items: array<int, array<string, mixed>>}>
     */
    public function menus(): array
    {
        return $this->menus;
    }

    /**
     * @return array{name: string, items: array<int, array<string, mixed>>}|null
     */
    public function menu(string $id): ?array
    {
        return $this->menus[$id] ?? null;
    }

    /**
     * Replaces every item in $menuId with $items — used to load persisted
     * menus at bootstrap and to save the admin Menus screen's form. Each
     * entry must have 'id', 'label', 'url'; missing ids get one generated
     * so callers restoring from storage that predates ids still work.
     *
     * @param array<int, array<string, mixed>> $items
     */
    public function setMenuItems(string $menuId, array $items): void
    {
        if (!isset($this->menus[$menuId])) {
            return;
        }

        $this->menus[$menuId]['items'] = array_values(array_map(
            static fn (array $item): array => self::normalizeItem($item, (string) ($item['id'] ?? self::generateId())),
            $items,
        ));
    }

    /**
     * @param array<string, mixed> $item
     */
    public function addMenuItem(string $menuId, array $item): ?string
    {
        if (!isset($this->menus[$menuId])) {
            return null;
        }

        $id = self::generateId();
        $this->menus[$menuId]['items'][] = self::normalizeItem($item, $id);

        return $id;
    }

    public function removeMenuItem(string $menuId, string $itemId): void
    {
        if (!isset($this->menus[$menuId])) {
            return;
        }

        // Removing an item promotes its own children to its former parent
        // rather than deleting a whole subtree, so a slip of the "Remove"
        // button can't silently wipe out an entire nested section.
        $parentId = null;

        foreach ($this->menus[$menuId]['items'] as $item) {
            if ($item['id'] === $itemId) {
                $parentId = $item['parentId'];

                break;
            }
        }

        $this->menus[$menuId]['items'] = array_values(array_map(
            static function (array $item) use ($itemId, $parentId): array {
                if ($item['parentId'] === $itemId) {
                    $item['parentId'] = $parentId;
                }

                return $item;
            },
            array_filter(
                $this->menus[$menuId]['items'],
                static fn (array $item): bool => $item['id'] !== $itemId,
            ),
        ));
    }

    public function assignMenuToLocation(string $location, ?string $menuId): void
    {
        if ($menuId === null || $menuId === '') {
            unset($this->locationAssignments[$location]);

            return;
        }

        $this->locationAssignments[$location] = self::menuId($menuId);
    }

    public function menuIdForLocation(string $location): ?string
    {
        return $this->locationAssignments[$location] ?? null;
    }

    /**
     * @return array<int, array{label: string, url: string, target: string}>
     */
    public function items(string $location): array
    {
        $menuId = $this->menuIdForLocation($location);

        if ($menuId !== null && isset($this->menus[$menuId])) {
            return $this->menus[$menuId]['items'];
        }

        return $this->assignments[$location] ?? [];
    }

    /**
     * The items assigned to $location, nested into a nav_menu()-ready tree
     * via each item's parentId — unlimited depth, same "flat rows in, tree
     * out" shape CommentService::publicTreeForPost() already uses for
     * comment replies. Hidden items are left out along with their
     * submenus, which would otherwise have nothing to hang from.
     *
     * @return array<int, array{item: array<string, mixed>, children: array<mixed>}>
     */
    public function itemTree(string $location): array
    {
        return self::buildTree($this->items($location), null);
    }

    public function hasItems(string $location): bool
    {
        return $this->itemTree($location) !== [];
    }

    /**
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array{item: array<string, mixed>, children: array<mixed>}>
     */
    private static function buildTree(array $items, ?string $parentId): array
    {
        $branch = [];

        foreach ($items as $item) {
            if (($item['parentId'] ?? null) !== $parentId || ($item['hidden'] ?? false) === true) {
                continue;
            }

            // Legacy assign()-populated items (no 'id') also have a null
            // parentId — recursing on null again would re-match every
            // sibling and loop forever, so only a real id can be a parent.
            $itemId = $item['id'] ?? null;

            $branch[] = [
                'item' => $item,
                'children' => $itemId !== null ? self::buildTree($items, $itemId) : [],
            ];
        }

        return $branch;
    }

    /**
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    private static function normalizeItem(array $item, string $id): array
    {
        return [
            'id' => $id,
            'label' => (string) ($item['label'] ?? ''),
            'url' => (string) ($item['url'] ?? ''),
            'target' => ($item['target'] ?? '_self') === '_blank' ? '_blank' : '_self',
            'cssClass' => (string) ($item['cssClass'] ?? ''),
            'rel' => (string) ($item['rel'] ?? ''),
            'titleAttribute' => (string) ($item['titleAttribute'] ?? ''),
            'parentId' => ($item['parentId'] ?? '') !== '' ? (string) $item['parentId'] : null,
            'hidden' => ($item['hidden'] ?? false) === true,
        ];
    }

    /**
     * PHP turns an all-digit array key into an integer, which breaks every place
     * that expects a menu id to be a string. Older sites may have saved one.
     */
    private static function menuId(string $id): string
    {
        return ctype_digit($id) ? 'm' . $id : $id;
    }

    // The letter keeps a random id from ever being all digits.
    private static function generateId(): string
    {
        return 'm' . bin2hex(random_bytes(6));
    }
}
