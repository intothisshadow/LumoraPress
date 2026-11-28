<?php

/**
 * Attributes fatal errors to a plugin or theme, records them and emails the recovery link.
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

use Closure;
use Throwable;

/**
 * Runs while the request is already failing, so nothing here may throw: a second
 * error inside the shutdown handler would hide the first.
 */
final class FatalErrorReporter
{
    private const ACTIVATION_ERROR_KEY = 'lp_activation_error';

    private ?string $activationRedirect = null;

    /**
     * @param Closure(string $subject, string $body): void $notify Emails the administrator.
     * @param Closure(string $token): string $recoveryUrl Returns '' when no trustworthy site address is known.
     */
    public function __construct(
        private readonly RecoveryStore $store,
        private readonly string $installRoot,
        private readonly Closure $notify,
        private readonly Closure $recoveryUrl,
    ) {
    }

    /**
     * Attribution uses only the file the error was raised in, so a core failure
     * that merely passes through a theme template never pauses the theme.
     *
     * @return ?array{type: ExtensionType, slug: string}
     */
    public function attribute(string $file): ?array
    {
        $file = str_replace('\\', '/', $file);
        $root = rtrim(str_replace('\\', '/', $this->installRoot), '/');
        $roots = [$root, str_replace('\\', '/', (string) realpath($root))];

        foreach (array_unique(array_filter($roots)) as $base) {
            foreach (['plugins' => ExtensionType::Plugin, 'themes' => ExtensionType::Theme] as $directory => $type) {
                $prefix = $base . '/content/' . $directory . '/';

                if (!str_starts_with($file, $prefix)) {
                    continue;
                }

                $parts = explode('/', substr($file, strlen($prefix)), 2);

                if (count($parts) === 2 && $parts[0] !== '') {
                    return ['type' => $type, 'slug' => $parts[0]];
                }
            }
        }

        return null;
    }

    /**
     * Records a failure and emails the administrator, at most once per interval.
     * Pass $extension when the caller already knows which one was loading.
     *
     * @param ?array{type: ExtensionType, slug: string} $extension
     */
    public function report(Throwable $exception, ?array $extension = null): void
    {
        try {
            $extension ??= $this->attribute($exception->getFile());

            if ($extension === null) {
                return;
            }

            $this->store->record(
                $extension['type'],
                $extension['slug'],
                $this->describe($exception),
                $this->relativePath($exception->getFile()),
                $exception->getLine(),
            );

            $token = $this->store->issueToken();

            if ($token !== null) {
                $this->email($extension, ($this->recoveryUrl)($token));
            }
        } catch (Throwable $failure) {
            error_log('[recovery] Could not report a fatal error: ' . $failure->getMessage());
        }
    }

    /**
     * The error message with server paths removed, safe to show an administrator.
     */
    public function describe(Throwable $exception): string
    {
        return mb_substr($this->relativePath($exception->getMessage()), 0, 500);
    }

    /**
     * Marks that a plugin or theme is being test-loaded, so a fatal error returns
     * the administrator to $redirectUrl instead of pausing anything.
     */
    public function beginActivation(string $redirectUrl): void
    {
        $this->activationRedirect = $redirectUrl;
    }

    public function endActivation(): void
    {
        $this->activationRedirect = null;
    }

    /**
     * Handles an uncaught error. Returns true when the response has been taken over.
     */
    public function handleFatal(Throwable $exception): bool
    {
        if ($this->activationRedirect === null) {
            $this->report($exception);

            return false;
        }

        $this->rememberActivationError($this->describe($exception));

        if (headers_sent()) {
            return false;
        }

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        header('Location: ' . $this->activationRedirect, true, 302);

        return true;
    }

    public function rememberActivationError(string $message): void
    {
        $_SESSION[self::ACTIVATION_ERROR_KEY] = $message;
    }

    public function takeActivationError(): ?string
    {
        $message = $_SESSION[self::ACTIVATION_ERROR_KEY] ?? null;
        unset($_SESSION[self::ACTIVATION_ERROR_KEY]);

        return is_string($message) ? $message : null;
    }

    private function relativePath(string $text): string
    {
        $root = rtrim($this->installRoot, '/');

        foreach (array_unique(array_filter([(string) realpath($root), $root])) as $base) {
            $text = str_replace($base . '/', '', $text);
        }

        return $text;
    }

    /**
     * @param array{type: ExtensionType, slug: string} $extension
     */
    private function email(array $extension, string $url): void
    {
        $name = $extension['type']->value . ' "' . $extension['slug'] . '"';

        $body = "Lumora Press hit a critical error in the {$name} on your site.\n\n";
        $body .= $url !== ''
            ? "Open this link and sign in as an administrator to start recovery mode, where the failing {$extension['type']->value} is paused for you only:\n\n{$url}\n\n"
                . "The link works for 24 hours. Visitors are not affected by recovery mode.\n\n"
            : "No recovery link could be created because the site address isn't set in Settings.\n\n";
        $body .= "If the link doesn't work, rename or delete the folder content/{$extension['type']->value}s/{$extension['slug']} on your server.\n";

        ($this->notify)('Your Lumora Press site has a critical error', $body);
    }
}
