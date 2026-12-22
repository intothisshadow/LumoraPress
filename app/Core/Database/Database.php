<?php

/**
 * Thin, reusable PDO wrapper; every query in the application goes through prepared statements here.
 *
 * @package LumoraPress
 * @subpackage Database
 * @author Ariane
 * @copyright Copyright (c) 2026 Ariane
 * @license GPL-3.0-or-later
 * @link https://coding.unloved-heart.net/scripts/lumorapress
 * @source https://github.com/intothisshadow/LumoraPress
 * @since 0.5.0
 */

declare(strict_types=1);

namespace LumoraPress\Core\Database;

use Closure;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * Thin, reusable PDO wrapper. All queries go through prepared statements;
 * no raw user input should ever be concatenated into SQL passed here.
 */
final class Database
{
    /**
     * Failures that often clear within a moment: the connection limit being full (1040, 1203),
     * the server refusing or dropping a connection while it restarts or is overloaded (2002,
     * 2006, 2013).
     */
    private const TRANSIENT_CONNECTION_ERRORS = [1040, 1203, 2002, 2006, 2013];

    /** An open connection the server closed: idle past wait_timeout, killed, or restarted. */
    private const LOST_CONNECTION_ERRORS = [2006, 2013];

    /** Kept short, because a waiting request holds a PHP worker during exactly the bursts that cause this. */
    private const RETRY_DELAY_MICROSECONDS = 300_000;

    /**
     * @param (Closure(): PDO)|null $reconnect opens a replacement when the server drops the
     *     connection mid-request; null for a wrapped connection that can't be reopened
     */
    private function __construct(
        private PDO $pdo,
        private readonly ?Closure $reconnect = null,
    ) {
    }

    /**
     * Connects to a MySQL/MariaDB server over PDO. This is the constructor
     * used everywhere in the running application.
     */
    public static function connect(
        string $host,
        string $database,
        string $username,
        string $password,
        string $charset = 'utf8mb4',
        int $port = 3306,
    ): self {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset);

        $open = static fn (): PDO => new PDO($dsn, $username, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            // Some hosts' PDO builds default to unbuffered results, where one
            // half-read result set blocks the next query (error 2014).
            // The PDO::MYSQL_* constants are deprecated on 8.5; Pdo\Mysql exists from 8.4.
            (class_exists(\Pdo\Mysql::class) ? \Pdo\Mysql::ATTR_USE_BUFFERED_QUERY : PDO::MYSQL_ATTR_USE_BUFFERED_QUERY) => true,
        ]);

        return new self(
            self::openWithRetry($open, usleep(...)),
            static fn (): PDO => self::openWithRetry($open, usleep(...)),
        );
    }

    /**
     * Opens a connection, trying once more after a short wait when the only problem is a
     * full connection limit. Public so the policy can be exercised without a server.
     *
     * @param Closure(): PDO $open
     * @param Closure(int): void $wait receives microseconds
     */
    public static function openWithRetry(Closure $open, Closure $wait): PDO
    {
        try {
            try {
                return $open();
            } catch (PDOException $exception) {
                if (!self::isTransientConnectionError($exception)) {
                    throw $exception;
                }

                $wait(self::RETRY_DELAY_MICROSECONDS);

                return $open();
            }
        } catch (PDOException $exception) {
            throw new DatabaseConnectionException('Unable to connect to the database.', previous: $exception);
        }
    }

    private static function isTransientConnectionError(PDOException $exception): bool
    {
        $code = (int) ($exception->errorInfo[1] ?? $exception->getCode());

        // 1226 is how a limit set on the account itself is reported; it also covers hourly quotas.
        return in_array($code, self::TRANSIENT_CONNECTION_ERRORS, true)
            || ($code === 1226 && str_contains($exception->getMessage(), 'max_user_connections'));
    }

    /**
     * Wraps an already-open PDO connection (e.g. an in-memory SQLite
     * connection in tests) without going through connect()'s network
     * connection. Production code never calls this directly; tests pass
     * $reconnect to stand in for a server that drops the connection.
     */
    public static function fromPdo(PDO $pdo, ?Closure $reconnect = null): self
    {
        return new self($pdo, $reconnect);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @param array<string, mixed> $params
     * @psalm-taint-sink sql $sql
     * @psalm-database-query $sql $params result
     */
    public function query(string $sql, array $params = []): PDOStatement
    {
        try {
            return $this->run($sql, $params);
        } catch (PDOException $exception) {
            if (!$this->canRetryOnNewConnection($exception, $sql)) {
                throw $exception;
            }

            $this->pdo = ($this->reconnect)();

            return $this->run($sql, $params);
        }
    }

    /**
     * @param array<string, mixed> $params
     */
    private function run(string $sql, array $params): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        return $statement;
    }

    /**
     * Shared hosts close connections a request is still using. Retrying on a fresh one is safe
     * outside a transaction, whose earlier statements the old connection would take with it.
     * Error 2013 can strike while a write is running, so only a read is repeated after it.
     */
    private function canRetryOnNewConnection(PDOException $exception, string $sql): bool
    {
        if ($this->reconnect === null || $this->pdo->inTransaction()) {
            return false;
        }

        $code = (int) ($exception->errorInfo[1] ?? $exception->getCode());

        if (!in_array($code, self::LOST_CONNECTION_ERRORS, true)) {
            return false;
        }

        return $code === 2006 || preg_match('/^\s*(SELECT|SHOW)\b/i', $sql) === 1;
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int, array<string, mixed>>
     * @psalm-taint-sink sql $sql
     * @psalm-database-query $sql $params rows
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->query($sql, $params)->fetchAll();
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     * @psalm-taint-sink sql $sql
     * @psalm-database-query $sql $params result
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        $statement = $this->query($sql, $params);
        $row = $statement->fetch();
        $statement->closeCursor();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $params
     * @psalm-taint-sink sql $sql
     * @psalm-database-query $sql $params value
     */
    public function fetchColumn(string $sql, array $params = []): mixed
    {
        $statement = $this->query($sql, $params);
        $value = $statement->fetchColumn();
        $statement->closeCursor();

        return $value === false ? null : $value;
    }

    /**
     * @param array<string, mixed> $params
     * @psalm-taint-sink sql $sql
     * @psalm-database-query $sql $params none
     */
    public function execute(string $sql, array $params = []): int
    {
        return $this->query($sql, $params)->rowCount();
    }

    /**
     * @param array<string, mixed> $params
     * @psalm-taint-sink sql $sql
     * @psalm-database-query $sql $params none
     */
    public function insertGetId(string $sql, array $params = []): string
    {
        $this->query($sql, $params);

        return $this->pdo->lastInsertId();
    }

    /**
     * Quotes a table or column name for MySQL/MariaDB, for names that cannot be
     * bound as parameters (for example ones read back from information_schema).
     *
     * @psalm-taint-escape sql
     */
    public static function quoteIdentifier(string $name): string
    {
        return '`' . str_replace('`', '``', $name) . '`';
    }

    public function transaction(callable $callback): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $result = $callback($this);
            $this->pdo->commit();

            return $result;
        } catch (Throwable $exception) {
            $this->pdo->rollBack();

            throw $exception;
        }
    }

    public function beginTransaction(): bool
    {
        return $this->pdo->beginTransaction();
    }

    public function commit(): bool
    {
        return $this->pdo->commit();
    }

    public function rollBack(): bool
    {
        return $this->pdo->rollBack();
    }
}
