<?php

/**
 * Sends posts to Tumblr through its API.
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

final class TumblrProvider implements CrosspostProvider
{
    private const AUTHORIZE_URL = 'https://www.tumblr.com/oauth2/authorize';
    private const API = 'https://api.tumblr.com/v2/';

    public function __construct(
        private readonly CredentialStore $store,
        private readonly HttpClient $http,
        private readonly string $siteOrigin,
        private readonly ?string $rejectedRequestFile = null,
    ) {
    }

    public function id(): string
    {
        return 'tumblr';
    }

    public function label(): string
    {
        return 'Tumblr';
    }

    public function features(): ProviderFeatures
    {
        return new ProviderFeatures(['publish' => 'Publish now', 'draft' => 'Save as draft', 'queue' => 'Add to queue'], tags: true);
    }

    public function fields(): array
    {
        return [
            new ProviderField('client_id', 'OAuth consumer key'),
            new ProviderField('client_secret', 'Secret key', secret: true),
        ];
    }

    public function setupHelp(string $redirectUri): string
    {
        return 'Register an application at https://www.tumblr.com/oauth/apps, set its OAuth2 redirect URL to '
            . $redirectUri . ' and copy its consumer key and secret key here.';
    }

    public function fieldValue(string $key): string
    {
        return $key === 'client_id' ? (string) ($this->store->all()['client_id'] ?? '') : '';
    }

    public function hasSecret(string $key): bool
    {
        return (string) ($this->store->all()[$key] ?? '') !== '';
    }

    public function saveSettings(array $values): void
    {
        $data = $this->store->all();
        $clientId = trim($values['client_id'] ?? '');
        $secret = trim($values['client_secret'] ?? '');

        // Tokens belong to one application, so changing it ends the connection.
        if ($clientId !== (string) ($data['client_id'] ?? '') || $secret !== '') {
            $data = ['client_secret' => (string) ($data['client_secret'] ?? '')];
        }

        $data['client_id'] = $clientId;

        if ($secret !== '') {
            $data['client_secret'] = $secret;
        }

        $this->store->save($data);
    }

    public function isConfigured(): bool
    {
        $data = $this->store->all();

        return ($data['client_id'] ?? '') !== '' && ($data['client_secret'] ?? '') !== '';
    }

    public function isConnected(): bool
    {
        return $this->isConfigured() && ($this->store->all()['access_token'] ?? '') !== '';
    }

    public function authorizationUrl(string $redirectUri, string $state): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => (string) ($this->store->all()['client_id'] ?? ''),
            'response_type' => 'code',
            'scope' => 'basic write offline_access',
            'state' => $state,
            'redirect_uri' => $redirectUri,
        ]);
    }

    public function completeConnection(array $query, string $redirectUri): void
    {
        $code = is_string($query['code'] ?? null) ? $query['code'] : '';

        if ($code === '') {
            throw new CrosspostException('Tumblr didn\'t grant access.', is_string($query['error'] ?? null) ? $query['error'] : '');
        }

        $this->storeTokens($this->requestToken([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
        ]));

        $user = $this->api('GET', 'user/info')['user'] ?? [];
        $blogs = [];
        $primary = '';

        foreach (is_array($user['blogs'] ?? null) ? $user['blogs'] : [] as $blog) {
            $name = (string) ($blog['name'] ?? '');

            if ($name === '') {
                continue;
            }

            $title = trim((string) ($blog['title'] ?? ''));
            $blogs[$name] = $title === '' || $title === $name ? $name : $title . ' (' . $name . ')';

            if (($blog['primary'] ?? false) === true) {
                $primary = $name;
            }
        }

        if ($blogs === []) {
            $this->disconnect();

            throw new CrosspostException('That Tumblr account has no blog to post to.');
        }

        $data = $this->store->all();
        $data['blogs'] = $blogs;
        $data['blog'] = $primary !== '' ? $primary : (string) array_key_first($blogs);
        $this->store->save($data);
    }

    public function disconnect(): void
    {
        $data = $this->store->all();

        $this->store->save(array_intersect_key($data, ['client_id' => true, 'client_secret' => true]));
    }

    public function destinations(): array
    {
        $blogs = $this->store->all()['blogs'] ?? [];

        return is_array($blogs) ? $blogs : [];
    }

    public function destination(): string
    {
        return (string) ($this->store->all()['blog'] ?? '');
    }

    public function chooseDestination(string $destination): void
    {
        if (!isset($this->destinations()[$destination])) {
            return;
        }

        $data = $this->store->all();
        $data['blog'] = $destination;
        $this->store->save($data);
    }

    public function send(CrosspostContent $content, string $mode, bool $fullContent): CrosspostResult
    {
        $blog = $this->destination();
        [$response, $note] = $this->publish('POST', 'blog/' . rawurlencode($blog) . '/posts', $content, $mode, $fullContent);

        return $this->result($blog, (string) ($response['id'] ?? ''), $note);
    }

    public function update(string $destination, string $remoteId, CrosspostContent $content, string $mode, bool $fullContent): CrosspostResult
    {
        [, $note] = $this->publish('PUT', 'blog/' . rawurlencode($destination) . '/posts/' . rawurlencode($remoteId), $content, $mode, $fullContent);

        return $this->result($destination, $remoteId, $note);
    }

    /**
     * Tumblr refuses some posts whose full-size images are large and gives no reason or limit,
     * so a refused post is tried once more with the thumbnails.
     *
     * @return array{0: array<string, mixed>, 1: string} The response and a note for the author.
     */
    private function publish(string $method, string $path, CrosspostContent $content, string $mode, bool $fullContent): array
    {
        $payload = $this->payload($content, $mode, $fullContent);

        try {
            return [$this->api($method, $path, $payload), ''];
        } catch (CrosspostException $exception) {
            $smaller = $this->payload($content, $mode, $fullContent, false);

            if ($exception->status !== 400 || $smaller === $payload) {
                throw $exception;
            }

            return [$this->api($method, $path, $smaller), 'Tumblr refused the full-size images, so thumbnails were sent instead.'];
        }
    }

    private function result(string $blog, string $id, string $note = ''): CrosspostResult
    {
        if ($id === '') {
            throw new CrosspostException('Tumblr accepted the request but didn\'t say which post it made. Check your blog before sending again.');
        }

        return new CrosspostResult($blog, $id, 'https://www.tumblr.com/' . rawurlencode($blog) . '/' . rawurlencode($id), $note);
    }

    /** @return array<string, mixed> */
    private function payload(CrosspostContent $content, string $mode, bool $fullContent, bool $fullImages = true): array
    {
        $blocks = [];

        if ($content->title !== '') {
            $blocks[] = ['type' => 'text', 'subtype' => 'heading1', 'text' => mb_substr($content->title, 0, 4096)];
        }

        $rows = [];

        if ($fullContent) {
            $converter = new TumblrContentConverter($this->siteOrigin, $fullImages);
            $body = $converter->convert($content->html);
            $offset = count($blocks);
            $rows = array_map(
                static fn (array $row): array => array_map(static fn (int $position): int => $position + $offset, $row),
                $converter->rows(count($body)),
            );
            array_push($blocks, ...$body);
        } elseif (trim($content->excerpt) !== '') {
            $blocks[] = ['type' => 'text', 'text' => mb_substr(trim($content->excerpt), 0, 4096)];
        }

        $label = $fullContent ? 'Originally published at ' : 'Read the full post at ';
        $site = $content->siteName !== '' ? $content->siteName : 'the original site';
        $blocks[] = [
            'type' => 'text',
            'text' => $label . $site,
            'formatting' => [['start' => mb_strlen($label), 'end' => mb_strlen($label . $site), 'type' => 'link', 'url' => $content->url]],
        ];

        $payload = ['content' => $blocks, 'state' => $mode === 'publish' ? 'published' : $mode, 'source_url' => $content->url];
        // A layout has to place every block, so it is only sent when some images share a row.
        if (array_filter($rows, static fn (array $row): bool => count($row) > 1) !== []) {
            $outside = array_diff(array_keys($blocks), ...$rows);
            $rows = array_merge($rows, array_map(static fn (int $position): array => [$position], array_values($outside)));
            usort($rows, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
            $payload['layout'] = [['type' => 'rows', 'display' => array_map(static fn (array $row): array => ['blocks' => $row], $rows)]];
        }

        $tags = array_filter(array_map(static fn (string $tag): string => trim(str_replace(',', ' ', $tag)), $content->tags));

        if ($tags !== []) {
            $payload['tags'] = implode(',', $tags);
        }

        return $payload;
    }

    /**
     * @param array<string, mixed>|null $body
     * @return array<string, mixed>
     */
    private function api(string $method, string $path, ?array $body = null): array
    {
        $send = fn (string $token): ?array => $this->http->request(
            $method,
            self::API . $path,
            ['Authorization: Bearer ' . $token, 'Content-Type: application/json', 'Accept: application/json'],
            $body === null ? null : (string) json_encode($body),
        );

        $response = $send($this->accessToken(false));

        if (($response['status'] ?? 0) === 401) {
            $response = $send($this->accessToken(true));
        }

        try {
            $data = $this->decode($response)['response'] ?? [];
        } catch (CrosspostException $exception) {
            if ($body !== null) {
                $this->keepRejectedRequest($method, $path, $body, $response);
            }

            throw $exception;
        }

        return is_array($data) ? $data : [];
    }

    /**
     * Tumblr's replies rarely say what it disliked, so the whole request is kept for the last failure.
     * It holds post content only, never keys or tokens.
     *
     * @param array<string, mixed> $body
     * @param array{status: int, body: string}|null $response
     */
    private function keepRejectedRequest(string $method, string $path, array $body, ?array $response): void
    {
        if ($this->rejectedRequestFile === null || !is_writable(dirname($this->rejectedRequestFile))) {
            return;
        }

        file_put_contents($this->rejectedRequestFile, (string) json_encode([
            'time' => date('c'),
            'request' => $method . ' ' . $path,
            'status' => $response['status'] ?? null,
            'response' => $response['body'] ?? null,
            'body' => $body,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    private function accessToken(bool $forceRefresh): string
    {
        $data = $this->store->all();

        if (!$forceRefresh && (int) ($data['expires_at'] ?? 0) > time() + 60) {
            return (string) $data['access_token'];
        }

        if (($data['refresh_token'] ?? '') === '') {
            throw new CrosspostException('The Tumblr connection has expired. Connect again under Settings › Crossposter.');
        }

        return $this->storeTokens($this->requestToken([
            'grant_type' => 'refresh_token',
            'refresh_token' => (string) $data['refresh_token'],
        ]));
    }

    /**
     * @param array<string, string> $grant
     * @return array<string, mixed>
     */
    private function requestToken(array $grant): array
    {
        $data = $this->store->all();
        $response = $this->http->request(
            'POST',
            self::API . 'oauth2/token',
            ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query($grant + [
                'client_id' => (string) ($data['client_id'] ?? ''),
                'client_secret' => (string) ($data['client_secret'] ?? ''),
            ]),
        );

        $token = $this->decode($response);

        if (!is_string($token['access_token'] ?? null)) {
            throw new CrosspostException('Tumblr didn\'t return an access token.');
        }

        return $token;
    }

    /**
     * Tumblr may replace the refresh token on every use, so the newest one is always kept.
     *
     * @param array<string, mixed> $token
     */
    private function storeTokens(array $token): string
    {
        $data = $this->store->all();
        $data['access_token'] = (string) $token['access_token'];
        $data['expires_at'] = time() + (int) ($token['expires_in'] ?? 0);

        if (is_string($token['refresh_token'] ?? null)) {
            $data['refresh_token'] = $token['refresh_token'];
        }

        $this->store->save($data);

        return $data['access_token'];
    }

    /**
     * @param array{status: int, body: string}|null $response
     * @return array<string, mixed>
     */
    private function decode(?array $response): array
    {
        if ($response === null) {
            throw new CrosspostException('Tumblr couldn\'t be reached. Try again later.');
        }

        $data = json_decode($response['body'], true);

        if ($response['status'] < 200 || $response['status'] >= 300 || !is_array($data)) {
            $message = match ($response['status']) {
                401 => 'Tumblr refused the connection. Connect again under Settings › Crossposter.',
                403 => 'Tumblr refused the post. A daily or queue limit may have been reached.',
                404 => 'Tumblr couldn\'t find that blog or post.',
                429 => 'Tumblr\'s rate limit was reached. Try again later.',
                default => 'Tumblr rejected the request (error ' . $response['status'] . ').',
            };

            throw new CrosspostException($message, mb_substr($response['body'], 0, 500), $response['status']);
        }

        return $data;
    }
}
