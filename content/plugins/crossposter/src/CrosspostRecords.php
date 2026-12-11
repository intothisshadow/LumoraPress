<?php

/**
 * Reads and writes the record of what has been sent where.
 *
 * @package LumoraPress
 * @subpackage Plugins
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.6.0
 */

declare(strict_types=1);

namespace LumoraPress\Plugins\Crossposter;

use LumoraPress\Core\Database\Database;

final class CrosspostRecords
{
    public function __construct(
        private readonly Database $database,
        private readonly string $tablePrefix,
    ) {
    }

    /**
     * The most recent send of a post to a service.
     *
     * @return array{id: int, destination: string, remote_id: string, remote_url: string, mode: string, extra_tags: string, include_post_tags: bool, sent_at: string}|null
     */
    public function latestFor(int $postId, string $service): ?array
    {
        $row = $this->database->fetchOne(
            'SELECT id, destination, remote_id, remote_url, mode, extra_tags, include_post_tags, sent_at FROM ' . $this->table()
            . ' WHERE post_id = :post_id AND service = :service ORDER BY id DESC LIMIT 1',
            ['post_id' => $postId, 'service' => $service],
        );

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'destination' => (string) $row['destination'],
            'remote_id' => (string) $row['remote_id'],
            'remote_url' => (string) $row['remote_url'],
            'mode' => (string) $row['mode'],
            'extra_tags' => (string) $row['extra_tags'],
            'include_post_tags' => (bool) $row['include_post_tags'],
            'sent_at' => (string) $row['sent_at'],
        ];
    }

    public function add(int $postId, string $service, CrosspostResult $result, string $mode, TagSelection $tags = new TagSelection()): void
    {
        $this->database->execute(
            'INSERT INTO ' . $this->table() . ' (post_id, service, destination, remote_id, remote_url, mode, extra_tags, include_post_tags, sent_at)'
            . ' VALUES (:post_id, :service, :destination, :remote_id, :remote_url, :mode, :extra_tags, :include_post_tags, :sent_at)',
            [
                'post_id' => $postId,
                'service' => $service,
                'destination' => $result->destination,
                'remote_id' => $result->remoteId,
                'remote_url' => $result->url,
                'mode' => $mode,
                'extra_tags' => $tags->stored(),
                'include_post_tags' => (int) $tags->includePostTags,
                'sent_at' => date('Y-m-d H:i:s'),
            ],
        );
    }

    public function markUpdated(int $id, CrosspostResult $result, string $mode, TagSelection $tags = new TagSelection()): void
    {
        $this->database->execute(
            'UPDATE ' . $this->table() . ' SET remote_id = :remote_id, remote_url = :remote_url, mode = :mode, extra_tags = :extra_tags, include_post_tags = :include_post_tags, sent_at = :sent_at WHERE id = :id',
            [
                'remote_id' => $result->remoteId,
                'remote_url' => $result->url,
                'mode' => $mode,
                'extra_tags' => $tags->stored(),
                'include_post_tags' => (int) $tags->includePostTags,
                'sent_at' => date('Y-m-d H:i:s'),
                'id' => $id,
            ],
        );
    }

    private function table(): string
    {
        return $this->tablePrefix . 'crosspost_records';
    }
}
