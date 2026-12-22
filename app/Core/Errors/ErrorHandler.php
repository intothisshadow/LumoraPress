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
use LumoraPress\Core\Database\DatabaseConnectionException;
use PDOException;
use Throwable;

/**
 * Converts PHP errors into exceptions, logs all failures to disk, and
 * renders a generic public message unless debug mode is enabled.
 */
final class ErrorHandler
{
    private const REPEAT_INTERVAL_SECONDS = 60;

    public function __construct(
        private readonly string $logDirectory,
        private readonly bool $debug = false,
    ) {
    }

    /** @var ?Closure(Throwable): bool */
    private ?Closure $interceptor = null;

    /** Set once a database error is logged, so the session write it breaks isn't logged a second time. */
    private bool $databaseFailureLogged = false;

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

        // The session handler can't save while the database is down; that failure is already in the log.
        if ($this->databaseFailureLogged && str_starts_with($message, 'session_write_close(): Failed to write session data')) {
            return true;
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
        $this->databaseFailureLogged = $this->databaseFailureLogged || $this->involvesDatabase($exception);

        if (!is_dir($this->logDirectory) || !is_writable($this->logDirectory)) {
            return;
        }

        $message = $this->messageWithCauses($exception);

        if ($exception instanceof DatabaseConnectionException) {
            $message = $this->limitRepeats($message);

            if ($message === null) {
                return;
            }
        }

        $entry = sprintf(
            "[%s] %s: %s in %s:%d\n%s\n\n",
            date('Y-m-d H:i:s'),
            $exception::class,
            $message,
            $exception->getFile(),
            $exception->getLine(),
            $exception->getTraceAsString(),
        );

        error_log($entry, 3, rtrim($this->logDirectory, '/') . '/error.log');
    }

    private function involvesDatabase(Throwable $exception): bool
    {
        for ($current = $exception; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof DatabaseConnectionException || $current instanceof PDOException) {
                return true;
            }
        }

        return false;
    }

    /**
     * A burst fails many requests with the same cause at once, which would bury every other
     * entry. Each cause is written once per interval; a marker file counts the rest (there
     * is no database to count them in) and the next entry reports the total.
     *
     * @return string|null the message to log, or null to skip this one
     */
    private function limitRepeats(string $message): ?string
    {
        $marker = rtrim($this->logDirectory, '/') . '/db-connection-' . hash('sha256', $message) . '.last';
        clearstatcache(true, $marker);
        $loggedAt = is_file($marker) ? (int) filemtime($marker) : null;
        $skipped = $loggedAt === null ? 0 : (int) file_get_contents($marker);

        if ($loggedAt !== null && time() - $loggedAt < self::REPEAT_INTERVAL_SECONDS) {
            file_put_contents($marker, (string) ($skipped + 1), LOCK_EX);
            // The interval runs from the last logged entry, not the last failure.
            touch($marker, $loggedAt);

            return null;
        }

        file_put_contents($marker, '0', LOCK_EX);

        return $skipped === 0 ? $message : sprintf('%s [%d more like this were not logged since the previous entry]', $message, $skipped);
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
        if ($exception instanceof DatabaseConnectionException) {
            $this->renderUnavailable($exception);

            return;
        }

        if (!headers_sent()) {
            http_response_code(500);
        }

        echo $this->debug ? $this->renderDebug($exception) : $this->renderFriendly();
    }

    private function renderUnavailable(DatabaseConnectionException $exception): void
    {
        $response = DatabaseUnavailableResponse::for($_SERVER);

        if (!headers_sent()) {
            http_response_code(DatabaseUnavailableResponse::STATUS);

            foreach ($response['headers'] as $header) {
                header($header);
            }
        }

        echo $this->debug ? $this->renderDebug($exception) : $response['body'];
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
