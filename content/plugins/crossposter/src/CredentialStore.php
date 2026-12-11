<?php

/**
 * Keeps one service's keys and tokens, encrypted, in the site's options.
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

use LumoraPress\Core\PressConfig;
use RuntimeException;

/**
 * The key is derived from the install's secret key, so a copy of the database
 * alone doesn't reveal the tokens. Without libsodium or a secret key nothing is stored.
 */
final class CredentialStore
{
    public function __construct(
        private readonly PressConfig $config,
        private readonly string $providerId,
    ) {
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $raw = base64_decode((string) $this->config->option($this->option(), ''), true);
        $key = $this->key();

        if ($key === null || $raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return [];
        }

        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $key,
        );
        $data = $plain === false ? null : json_decode($plain, true);

        return is_array($data) ? $data : [];
    }

    /**
     * @param array<string, mixed> $data
     * @throws CrosspostException
     */
    public function save(array $data): void
    {
        $key = $this->key();

        if ($key === null) {
            throw new CrosspostException('Keys can\'t be stored safely: PHP\'s sodium extension and a secret_key in config/config.php are both required.');
        }

        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $plain = (string) json_encode($data);
        $this->config->setOption($this->option(), base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $key)));
    }

    private function option(): string
    {
        return 'crosspost_' . $this->providerId;
    }

    private function key(): ?string
    {
        try {
            $secretKey = (string) $this->config->get('secret_key', '');
        } catch (RuntimeException) {
            return null;
        }

        if ($secretKey === '' || !function_exists('sodium_crypto_secretbox')) {
            return null;
        }

        return hash('sha256', 'crosspost-credentials|' . $secretKey, true);
    }
}
