<?php

/**
 * The tools a plugin's uninstall routine uses to remove its own data.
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

namespace LumoraPress\Core\Plugin;

use InvalidArgumentException;
use LumoraPress\Core\Database\Database;
use LumoraPress\Core\PressConfig;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;

/**
 * Database changes run inside one transaction. Files can't be rolled back, so
 * they are only queued here and removed after it commits.
 */
final class UninstallContext
{
    /** @var array<int, string> */
    private array $storagePaths = [];

    public function __construct(
        public readonly Database $database,
        public readonly string $tablePrefix,
        public readonly PressConfig $config,
        private readonly string $storageDirectory,
    ) {
    }

    /**
     * Deletes every row but keeps the table: a table created by a migration that
     * has already run would not be created again.
     */
    public function emptyTables(string ...$tables): void
    {
        foreach ($tables as $table) {
            $this->database->execute('DELETE FROM ' . $this->tablePrefix . $this->identifier($table));
        }
    }

    public function deleteOptions(string ...$names): void
    {
        foreach ($names as $name) {
            $this->config->deleteOption($name);
        }
    }

    public function clearUserColumn(string $column): void
    {
        $column = $this->identifier($column);
        $this->database->execute("UPDATE {$this->tablePrefix}users SET {$column} = NULL");
    }

    public function deleteNotifications(string $type): void
    {
        $this->database->execute("DELETE FROM {$this->tablePrefix}notifications WHERE type = :type", ['type' => $type]);
    }

    /**
     * Queues a file or directory inside storage/ for removal.
     */
    public function removeStorage(string $relativePath): void
    {
        if (preg_match('#^[a-z0-9][a-z0-9._-]*(/[a-z0-9][a-z0-9._-]*)*$#i', $relativePath) !== 1) {
            throw new InvalidArgumentException('Only paths inside the storage directory can be removed.');
        }

        $this->storagePaths[] = $relativePath;
    }

    public function removeQueuedFiles(): void
    {
        foreach ($this->storagePaths as $relativePath) {
            $this->remove(rtrim($this->storageDirectory, '/') . '/' . $relativePath);
        }

        $this->storagePaths = [];
    }

    private function remove(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            if (!unlink($path)) {
                throw new RuntimeException('A stored file could not be removed.');
            }

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($items as $item) {
            $removed = $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());

            if (!$removed) {
                throw new RuntimeException('A stored file could not be removed.');
            }
        }

        if (!rmdir($path)) {
            throw new RuntimeException('A stored directory could not be removed.');
        }
    }

    private function identifier(string $name): string
    {
        if (preg_match('/^[a-z0-9_]+$/', $name) !== 1) {
            throw new InvalidArgumentException('Invalid table or column name.');
        }

        return $name;
    }
}
