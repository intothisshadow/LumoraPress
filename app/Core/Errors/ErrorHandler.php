<?php

/**
 * Central error and exception handler: logs details internally, shows a generic message publicly.
 *
 * @package LumoraPress
 * @subpackage Errors
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Errors;

use Closure;
use ErrorException;
use Throwable;

/**
 * Converts PHP errors into exceptions, logs all failures to disk, and
 * renders a generic public message unless debug mode is enabled.
 */
final class ErrorHandler
{
    public function __construct(
        private readonly string $logDirectory,
        private readonly bool $debug = false,
    ) {
    }

    /** @var ?Closure(Throwable): bool */
    private ?Closure $interceptor = null;

    /**
     * Runs after an uncaught error is logged. Returning true means it has sent
     * the response itself.
     *
     * @param Closure(Throwable): bool $interceptor
     */
    public function setInterceptor(Closure $interceptor): void
    {
        $this->interceptor = $interceptor;
    }

    public function register(): void
    {
        error_reporting(E_ALL);
        ini_set('display_errors', '0');

        set_error_handler($this->handleError(...));
        set_exception_handler($this->handleException(...));
        register_shutdown_function($this->handleShutdown(...));
    }

    /**
     * @throws ErrorException
     */
    public function handleError(int $severity, string $message, string $file, int $line): bool
    {
        if (!(error_reporting() & $severity)) {
            return false;
        }

        throw new ErrorException($message, 0, $severity, $file, $line);
    }

    public function handleException(Throwable $exception): void
    {
        $this->log($exception);
        $this->respond($exception);
    }

    public function handleShutdown(): void
    {
        $error = error_get_last();

        if ($error === null) {
            return;
        }

        $fatalSeverities = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR];

        if (!in_array($error['type'], $fatalSeverities, true)) {
            return;
        }

        $exception = new ErrorException(
            $error['message'],
            0,
            $error['type'],
            $error['file'],
            $error['line'],
        );

        $this->log($exception);
        $this->respond($exception);
    }

    /**
     * Logs an error the caller recovered from.
     */
    public function logCaught(Throwable $exception): void
    {
        $this->log($exception);
    }

    private function respond(Throwable $exception): void
    {
        if ($this->interceptor !== null && ($this->interceptor)($exception)) {
            return;
        }

        $this->render($exception);
    }

    private function log(Throwable $exception): void
    {
        $entry = sprintf(
            "[%s] %s: %s in %s:%d\n%s\n\n",
            date('Y-m-d H:i:s'),
            $exception::class,
            $this->messageWithCauses($exception),
            $exception->getFile(),
            $exception->getLine(),
            $exception->getTraceAsString(),
        );

        $logFile = rtrim($this->logDirectory, '/') . '/error.log';

        if (is_dir($this->logDirectory) && is_writable($this->logDirectory)) {
            error_log($entry, 3, $logFile);
        }
    }

    /**
     * Wrapper exceptions such as DatabaseConnectionException deliberately carry
     * a generic message, so the real reason (e.g. "Too many connections") only
     * lives on the previous exception. Appending it to the single header line
     * keeps it visible in the log viewer's Message column and parseable by
     * ErrorLogReader; whitespace is collapsed so it can't split the entry.
     */
    private function messageWithCauses(Throwable $exception): string
    {
        $message = $exception->getMessage();

        for ($previous = $exception->getPrevious(); $previous !== null; $previous = $previous->getPrevious()) {
            $message .= sprintf(
                ' [caused by %s: %s]',
                $previous::class,
                trim((string) preg_replace('/\s+/', ' ', $previous->getMessage())),
            );
        }

        return $message;
    }

    private function render(Throwable $exception): void
    {
        if (!headers_sent()) {
            http_response_code(500);
        }

        echo $this->debug ? $this->renderDebug($exception) : $this->renderFriendly();
    }

    private function renderFriendly(): string
    {
        return <<<'HTML'
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <title>Critical error</title>
            </head>
            <body>
                <h1>There has been a critical error on this website</h1>
                <p>Please try again later.</p>
            </body>
            </html>
            HTML;
    }

    private function renderDebug(Throwable $exception): string
    {
        $class = htmlspecialchars($exception::class, ENT_QUOTES, 'UTF-8');
        $message = htmlspecialchars($exception->getMessage(), ENT_QUOTES, 'UTF-8');
        $file = htmlspecialchars($exception->getFile(), ENT_QUOTES, 'UTF-8');
        $line = $exception->getLine();
        $trace = htmlspecialchars($exception->getTraceAsString(), ENT_QUOTES, 'UTF-8');

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="utf-8">
                <title>{$class}: {$message}</title>
            </head>
            <body>
                <h1>{$class}</h1>
                <p>{$message}</p>
                <p><code>{$file}:{$line}</code></p>
                <pre>{$trace}</pre>
            </body>
            </html>
            HTML;
    }
}
