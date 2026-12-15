<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use RuntimeException;

/**
 * Keeps two applies from running at the same time on the same database, so that a
 * second deploy waits and then plans against what the first one left.
 *
 * The lock belongs to the database session and goes away with it, so a process that
 * dies never leaves it behind:
 *  - MySQL and MariaDB: GET_LOCK() (server-wide, so the name includes the database);
 *  - PostgreSQL: session advisory lock (per database);
 *  - SQL Server: sp_getapplock with a session owner (per database);
 *  - SQLite: flock() on "<database file>.ddm-lock"; nothing for in-memory databases,
 *    which only one connection can see anyway.
 *
 * @internal
 */
final class ApplyLock
{
    /** @var resource|null */
    private $file = null;
    private bool $held = false;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $name = 'ddm_apply',
    ) {
    }

    /**
     * Waits for the lock up to $timeout seconds.
     *
     * @throws LockNotAcquired when another apply still holds it after the timeout
     */
    public function acquire(int $timeout = 60): void
    {
        if ($this->held) {
            return;
        }

        $platform = $this->connection->getDatabasePlatform();

        $acquired = match (true) {
            $platform instanceof AbstractMySQLPlatform => $this->connection->fetchOne(
                'SELECT GET_LOCK(?, ?)',
                [$this->mysqlName(), $timeout],
            ) == 1,
            $platform instanceof PostgreSQLPlatform => $this->poll(
                $timeout,
                fn (): bool => (bool) $this->connection->fetchOne('SELECT pg_try_advisory_lock(hashtext(?))', [$this->name]),
            ),
            $platform instanceof SQLServerPlatform => $this->sqlServerAcquire($timeout),
            $platform instanceof SQLitePlatform => $this->sqliteAcquire($timeout),
            default => true,
        };

        if (! $acquired) {
            throw new LockNotAcquired(sprintf(
                'Another apply is running on this database (lock "%s" still held after %d s). Nothing was changed.',
                $this->name,
                $timeout,
            ));
        }

        $this->held = true;
    }

    public function release(): void
    {
        if (! $this->held) {
            return;
        }

        $this->held = false;
        $platform   = $this->connection->getDatabasePlatform();

        match (true) {
            $platform instanceof AbstractMySQLPlatform => $this->connection->fetchOne('SELECT RELEASE_LOCK(?)', [$this->mysqlName()]),
            $platform instanceof PostgreSQLPlatform    => $this->connection->fetchOne('SELECT pg_advisory_unlock(hashtext(?))', [$this->name]),
            $platform instanceof SQLServerPlatform     => $this->connection->executeStatement(
                "EXEC sp_releaseapplock @Resource = ?, @LockOwner = 'Session'",
                [$this->name],
            ),
            default => null,
        };

        if ($this->file !== null) {
            flock($this->file, LOCK_UN);
            fclose($this->file);
            $this->file = null;
        }
    }

    public function isHeld(): bool
    {
        return $this->held;
    }

    /**
     * Runs $callback while holding the lock.
     *
     * @template T
     *
     * @param \Closure(): T $callback
     *
     * @return T
     */
    public function synchronized(\Closure $callback, int $timeout = 60): mixed
    {
        $this->acquire($timeout);

        try {
            return $callback();
        } finally {
            $this->release();
        }
    }

    /** MySQL lock names are server-wide and at most 64 characters. */
    private function mysqlName(): string
    {
        $database = (string) $this->connection->fetchOne('SELECT DATABASE()');

        return substr($this->name, 0, 40) . ':' . substr(sha1($database), 0, 16);
    }

    /** @param \Closure(): bool $try */
    private function poll(int $timeout, \Closure $try): bool
    {
        $deadline = microtime(true) + $timeout;

        while (true) {
            if ($try()) {
                return true;
            }

            if (microtime(true) >= $deadline) {
                return false;
            }

            usleep(200_000);
        }
    }

    private function sqlServerAcquire(int $timeout): bool
    {
        $result = $this->connection->fetchOne(
            "SET NOCOUNT ON; DECLARE @r int; EXEC @r = sp_getapplock @Resource = ?, @LockMode = 'Exclusive', @LockOwner = 'Session', @LockTimeout = ?; SELECT @r",
            [$this->name, $timeout * 1000],
        );

        // 0: granted, 1: granted after waiting; negative: timeout, deadlock, error.
        return is_numeric($result) && (int) $result >= 0;
    }

    private function sqliteAcquire(int $timeout): bool
    {
        $path = null;

        foreach ($this->connection->fetchAllAssociative('PRAGMA database_list') as $row) {
            if (($row['name'] ?? null) === 'main') {
                $path = (string) ($row['file'] ?? '');
            }
        }

        if ($path === null || $path === '') {
            return true;
        }

        $file = fopen($path . '.ddm-lock', 'c');

        if ($file === false) {
            throw new RuntimeException(sprintf('Cannot open the lock file %s.ddm-lock.', $path));
        }

        $acquired = $this->poll($timeout, static fn (): bool => flock($file, LOCK_EX | LOCK_NB));

        if (! $acquired) {
            fclose($file);

            return false;
        }

        $this->file = $file;

        return true;
    }

    public function __destruct()
    {
        if ($this->file !== null) {
            flock($this->file, LOCK_UN);
            fclose($this->file);
        }
    }
}
