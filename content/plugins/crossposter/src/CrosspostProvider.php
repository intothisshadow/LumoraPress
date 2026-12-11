<?php

/**
 * The interface every crosspost service implements.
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

/**
 * A service only talks to its own API. Permissions, CSRF, sent records,
 * duplicate warnings and logging are handled by CrosspostService and the screens.
 */
interface CrosspostProvider
{
    /** Lowercase letters, digits and hyphens; used in option names and records. */
    public function id(): string;

    public function label(): string;

    public function features(): ProviderFeatures;

    /** @return array<int, ProviderField> */
    public function fields(): array;

    /** Shown above the settings fields. $redirectUri is the address to register with the service. */
    public function setupHelp(string $redirectUri): string;

    /** The saved value of a non-secret field; always empty for a secret one. */
    public function fieldValue(string $key): string;

    public function hasSecret(string $key): bool;

    /**
     * A blank secret keeps the saved one.
     *
     * @param array<string, string> $values
     * @throws CrosspostException
     */
    public function saveSettings(array $values): void;

    public function isConfigured(): bool;

    public function isConnected(): bool;

    public function authorizationUrl(string $redirectUri, string $state): string;

    /**
     * @param array<string, mixed> $query The callback's query string, after the state was verified.
     * @throws CrosspostException
     */
    public function completeConnection(array $query, string $redirectUri): void;

    public function disconnect(): void;

    /** @return array<string, string> Accounts or blogs that can be posted to, id => label. */
    public function destinations(): array;

    public function destination(): string;

    public function chooseDestination(string $destination): void;

    /** @throws CrosspostException */
    public function send(CrosspostContent $content, string $mode, bool $fullContent): CrosspostResult;

    /** @throws CrosspostException */
    public function update(string $destination, string $remoteId, CrosspostContent $content, string $mode, bool $fullContent): CrosspostResult;
}
