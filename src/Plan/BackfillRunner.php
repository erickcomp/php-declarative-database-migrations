<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use Closure;
use Doctrine\DBAL\Connection;
use RuntimeException;

/**
 * Runs expression and PHP-callback backfills. Every query only touches rows where the
 * column is still NULL, so a backfill interrupted halfway can simply run again
 * (important on MySQL and MariaDB, where DDL is not transactional).
 *
 * @internal
 */
final readonly class BackfillRunner
{
    /** @param list<string> $primaryKey */
    public function __construct(
        private string $table,
        private string $column,
        private array $primaryKey,
        private int $batchSize,
        private string $columnType,
    ) {
    }

    public function canBatchByRange(): bool
    {
        return count($this->primaryKey) === 1;
    }

    public function runExpression(Connection $connection, string $expression): void
    {
        $table  = $connection->quoteSingleIdentifier($this->table);
        $column = $connection->quoteSingleIdentifier($this->column);
        $update = sprintf('UPDATE %s SET %s = %s WHERE %s IS NULL', $table, $column, $expression, $column);

        if (! $this->canBatchByRange()) {
            $connection->executeStatement($update);

            return;
        }

        $key   = $connection->quoteSingleIdentifier($this->primaryKey[0]);
        $range = $connection->fetchAssociative(sprintf(
            'SELECT MIN(%s) AS lo, MAX(%s) AS hi FROM %s WHERE %s IS NULL',
            $key,
            $key,
            $table,
            $column,
        ));

        $lo = $range['lo'] ?? null;
        $hi = $range['hi'] ?? null;

        if ($lo === null || $hi === null) {
            return;
        }

        if (! is_numeric($lo) || ! is_numeric($hi) || (string) (int) $lo !== (string) $lo || (string) (int) $hi !== (string) $hi) {
            $connection->executeStatement($update);

            return;
        }

        for ($start = (int) $lo; $start <= (int) $hi; $start += $this->batchSize) {
            $connection->executeStatement(
                $update . sprintf(' AND %s BETWEEN ? AND ?', $key),
                [$start, $start + $this->batchSize - 1],
            );
        }
    }

    /** @param Closure(array<string, mixed>): mixed $callback */
    public function runCallback(Connection $connection, Closure $callback): void
    {
        $platform = $connection->getDatabasePlatform();
        $table    = $connection->quoteSingleIdentifier($this->table);
        $column   = $connection->quoteSingleIdentifier($this->column);
        $keys     = array_map($connection->quoteSingleIdentifier(...), $this->primaryKey);

        $select = $platform->modifyLimitQuery(
            sprintf('SELECT * FROM %s WHERE %s IS NULL ORDER BY %s', $table, $column, implode(', ', $keys)),
            $this->batchSize,
        );

        $update = sprintf(
            'UPDATE %s SET %s = ? WHERE %s',
            $table,
            $column,
            implode(' AND ', array_map(static fn (string $k): string => $k . ' = ?', $keys)),
        );

        while (($rows = $connection->fetchAllAssociative($select)) !== []) {
            foreach ($rows as $row) {
                $row   = array_change_key_case($row, CASE_LOWER) + $row;
                $value = $callback($row);

                if ($value === null) {
                    throw new RuntimeException(sprintf(
                        'The backfill callback of %s.%s returned null for a row; it must return a value.',
                        $this->table,
                        $this->column,
                    ));
                }

                $params = [$value];

                foreach ($this->primaryKey as $keyColumn) {
                    $params[] = $row[strtolower($keyColumn)];
                }

                $connection->executeStatement($update, $params, [$this->columnType]);
            }
        }
    }
}
