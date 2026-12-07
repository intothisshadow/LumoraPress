<?php

/**
 * Discovers and loads active plugins from content/plugins.
 *
 * @package LumoraPress
 * @subpackage Core
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Core;

use LumoraPress\Core\Filesystem\DirectoryName;
use LumoraPress\Core\Hooks\HookManager;
use Throwable;

/**
 * Discovers and loads plugins from content/plugins. Each plugin is a
 * directory containing a file of the same name (content/plugins/foo/foo.php)
 * which registers its hooks via the procedural add_action()/add_filter()
 * bridge (see include/hooks.php) at load time — this class only requires
 * the file, it doesn't touch HookManager directly.
 */
final class PluginManager
{
    /** @var array<int, string> */
    private array $loaded = [];

    /** @var array<string, Throwable> */
    private array $failures = [];

    public function __construct(
        private readonly string $pluginsPath,
        private readonly ?HookManager $hooks = null,
    ) {
    }

    /**
     * @param array<int, string> $activePlugins
     * @param array<int, string> $paused Plugins held back by recovery mode.
     */
    public function loadActive(array $activePlugins, array $paused = []): void
    {
        foreach ($activePlugins as $plugin) {
            if (!in_array($plugin, $paused, true)) {
                $this->load($plugin);
            }
        }
    }

    /**
     * Returns false for a missing plugin, or one that threw while loading; the
     * latter is also listed in failures().
     */
    public function load(string $plugin): bool
    {
        if ($this->isMissing($plugin)) {
            return false;
        }

        $snapshot = $this->hooks?->snapshot();

        try {
            require_once $this->mainFile($plugin);
        } catch (Throwable $exception) {
            // Hooks registered before the failure may depend on code that never got defined.
            if ($snapshot !== null) {
                $this->hooks?->restore($snapshot);
            }

            $this->failures[$plugin] = $exception;

            return false;
        }

        $this->loaded[] = $plugin;

        return true;
    }

    public function isMissing(string $plugin): bool
    {
        return !DirectoryName::isValid($plugin) || !is_file($this->mainFile($plugin));
    }

    /**
     * @return array<string, Throwable>
     */
    public function failures(): array
    {
        return $this->failures;
    }

    /**
     * @return array<int, string>
     */
    public function loaded(): array
    {
        return $this->loaded;
    }

    private function mainFile(string $plugin): string
    {
        $plugin = DirectoryName::assertValid($plugin);

        return rtrim($this->pluginsPath, '/') . '/' . $plugin . '/' . $plugin . '.php';
    }

    /**
     * Plugin directory names found on disk, regardless of active state.
     *
     * @return array<int, string>
     */
    public function discover(): array
    {
        $dirs = glob(rtrim($this->pluginsPath, '/') . '/*', GLOB_ONLYDIR) ?: [];

        return array_map('basename', $dirs);
    }
}
