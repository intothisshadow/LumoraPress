<?php

/**
 * Persists recorded plugin and theme failures and the emailed recovery token.
 *
 * @package LumoraPress
 * @subpackage Recovery
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 1.3.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Recovery;

use LumoraPress\Core\PressConfig;

/**
 * Everything lives in one option. Only a hash of the recovery token is stored,
 * so reading the database or a backup doesn't yield a usable link.
 */
final class RecoveryStore
{
    public const OPTION = 'recovery_state';

    public const TOKEN_LIFETIME_SECONDS = 86400;

    public const EMAIL_INTERVAL_SECONDS = 86400;

    public function __construct(private readonly PressConfig $config)
    {
    }

    /**
     * @return array<int, array{type: ExtensionType, slug: string, message: string, file: string, line: int, time: int}>
     */
    public function errors(?ExtensionType $type = null): array
    {
        $errors = [];

        foreach ($this->read()['errors'] as $entry) {
            if (!is_array($entry)) {
                continue;
            }

            $entryType = ExtensionType::tryFrom((string) ($entry['type'] ?? ''));

            if ($entryType === null || ($type !== null && $entryType !== $type)) {
                continue;
            }

            $errors[] = [
                'type' => $entryType,
                'slug' => (string) ($entry['slug'] ?? ''),
                'message' => (string) ($entry['message'] ?? ''),
                'file' => (string) ($entry['file'] ?? ''),
                'line' => (int) ($entry['line'] ?? 0),
                'time' => (int) ($entry['time'] ?? 0),
            ];
        }

        return $errors;
    }

    /**
     * @return array<int, string>
     */
    public function failedSlugs(ExtensionType $type): array
    {
        return array_column($this->errors($type), 'slug');
    }

    public function record(ExtensionType $type, string $slug, string $message, string $file, int $line): void
    {
        $state = $this->read();
        $key = $type->value . ':' . $slug;
        $previous = $state['errors'][$key] ?? null;

        // A broken extension fails on every request, so an unchanged error is not written again.
        if (
            is_array($previous)
            && ($previous['message'] ?? null) === $message
            && ($previous['file'] ?? null) === $file
            && ($previous['line'] ?? null) === $line
        ) {
            return;
        }

        $state['errors'][$key] = [
            'type' => $type->value,
            'slug' => $slug,
            'message' => $message,
            'file' => $file,
            'line' => $line,
            'time' => time(),
        ];

        $this->write($state);
    }

    public function clear(ExtensionType $type, string $slug): void
    {
        $state = $this->read();
        $key = $type->value . ':' . $slug;

        if (!isset($state['errors'][$key])) {
            return;
        }

        unset($state['errors'][$key]);

        // With everything resolved, the next failure is news and gets its own email.
        if ($state['errors'] === []) {
            $state['token_hash'] = '';
            $state['token_expires'] = 0;
            $state['emailed_at'] = 0;
        }

        $this->write($state);
    }

    /**
     * Returns a new token, or null while the last email is still recent.
     */
    public function issueToken(?int $now = null): ?string
    {
        $now ??= time();
        $state = $this->read();

        if ($state['emailed_at'] > 0 && $now - $state['emailed_at'] < self::EMAIL_INTERVAL_SECONDS) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $state['token_hash'] = hash('sha256', $token);
        $state['token_expires'] = $now + self::TOKEN_LIFETIME_SECONDS;
        $state['emailed_at'] = $now;
        $this->write($state);

        return $token;
    }

    public function verifyToken(string $token, ?int $now = null): bool
    {
        $state = $this->read();

        return $token !== ''
            && $state['token_hash'] !== ''
            && ($now ?? time()) < $state['token_expires']
            && hash_equals($state['token_hash'], hash('sha256', $token));
    }

    public function consumeToken(): void
    {
        $state = $this->read();
        $state['token_hash'] = '';
        $state['token_expires'] = 0;
        $this->write($state);
    }

    /**
     * @return array{errors: array<string, mixed>, token_hash: string, token_expires: int, emailed_at: int}
     */
    private function read(): array
    {
        $raw = $this->config->option(self::OPTION, '');
        $state = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $state = is_array($state) ? $state : [];

        return [
            'errors' => is_array($state['errors'] ?? null) ? $state['errors'] : [],
            'token_hash' => (string) ($state['token_hash'] ?? ''),
            'token_expires' => (int) ($state['token_expires'] ?? 0),
            'emailed_at' => (int) ($state['emailed_at'] ?? 0),
        ];
    }

    /**
     * @param array{errors: array<string, mixed>, token_hash: string, token_expires: int, emailed_at: int} $state
     */
    private function write(array $state): void
    {
        $this->config->setOption(self::OPTION, (string) json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE));
    }
}
