<?php

/**
 * Runs a plugin's uninstall routine so its data can be removed along with its files.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Services;

use Closure;
use LumoraPress\Core\Database\Database;
use LumoraPress\Core\Filesystem\DirectoryName;
use LumoraPress\Core\Plugin\UninstallContext;
use LumoraPress\Core\PressConfig;
use RuntimeException;
use Throwable;

/**
 * A routine is content/plugins/{slug}/uninstall.php, returning
 * ['erases' => string, 'backup' => ?string, 'run' => Closure(UninstallContext): void].
 * Only that file is required, never the plugin's main file, so it works for an
 * inactive plugin.
 */
final class PluginUninstaller
{
    private const FILE = 'uninstall.php';

    /**
     * @param ?Closure(Throwable): void $logger
     */
    public function __construct(
        private readonly string $pluginsPath,
        private readonly Database $database,
        private readonly string $tablePrefix,
        private readonly PressConfig $config,
        private readonly string $storageDirectory,
        private readonly ?Closure $logger = null,
    ) {
    }

    public function hasRoutine(string $slug): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9_-]*$/i', $slug) === 1 && is_file($this->file($slug));
    }

    /**
     * What the routine erases and what to back up first, or null when there is no
     * usable routine.
     *
     * @return ?array{erases: string, backup: ?string}
     */
    public function describe(string $slug): ?array
    {
        if (!$this->hasRoutine($slug)) {
            return null;
        }

        try {
            $routine = $this->load($slug);
        } catch (Throwable $exception) {
            $this->log($exception);

            return null;
        }

        return ['erases' => $routine['erases'], 'backup' => $routine['backup']];
    }

    /**
     * Returns false, after logging why, if the data could not all be removed.
     */
    public function run(string $slug): bool
    {
        try {
            $routine = $this->load($slug);
            $context = new UninstallContext($this->database, $this->tablePrefix, $this->config, $this->storageDirectory);
            $this->database->transaction(static function () use ($routine, $context): void {
                ($routine['run'])($context);
            });
            $context->removeQueuedFiles();
        } catch (Throwable $exception) {
            $this->log($exception);

            return false;
        }

        return true;
    }

    /**
     * @return array{erases: string, backup: ?string, run: Closure}
     */
    private function load(string $slug): array
    {
        if (!$this->hasRoutine($slug)) {
            throw new RuntimeException("Plugin {$slug} has no uninstall routine.");
        }

        $routine = require $this->file($slug);

        if (!is_array($routine) || !is_string($routine['erases'] ?? null) || !($routine['run'] ?? null) instanceof Closure) {
            throw new RuntimeException("Plugin {$slug} has an invalid uninstall routine.");
        }

        return [
            'erases' => $routine['erases'],
            'backup' => is_string($routine['backup'] ?? null) ? $routine['backup'] : null,
            'run' => $routine['run'],
        ];
    }

    private function log(Throwable $exception): void
    {
        if ($this->logger !== null) {
            ($this->logger)($exception);
        }
    }

    private function file(string $slug): string
    {
        return rtrim($this->pluginsPath, '/') . '/' . DirectoryName::assertValid($slug) . '/' . self::FILE;
    }
}
