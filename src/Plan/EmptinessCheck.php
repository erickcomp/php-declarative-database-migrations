<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use Doctrine\DBAL\Connection;

/**
 * The check of a drop declared with requireEmpty: true. $sql counts what would be lost
 * (rows of the table, or non-null values of the column); apply runs it right before the
 * DROP and stops when the count is not zero.
 *
 * @internal
 */
final readonly class EmptinessCheck
{
    public function __construct(
        public string $sql,
        public string $what,
    ) {
    }

    public static function forTable(Connection $connection, string $table): self
    {
        return new self(
            'SELECT COUNT(*) FROM ' . $connection->quoteSingleIdentifier($table),
            'table ' . $table,
        );
    }

    public static function forColumn(Connection $connection, string $table, string $column): self
    {
        $quoted = $connection->quoteSingleIdentifier($column);

        return new self(
            sprintf('SELECT COUNT(*) FROM %s WHERE %s IS NOT NULL', $connection->quoteSingleIdentifier($table), $quoted),
            sprintf('column %s.%s', $table, $column),
        );
    }

    /** What would be lost: rows of the table, or non-null values of the column. */
    public function count(Connection $connection): int
    {
        return (int) $connection->fetchOne($this->sql);
    }

    public function describeFailure(int $count): string
    {
        return str_starts_with($this->what, 'table ')
            ? sprintf('Table %s has %d row(s); requireEmpty: true forbids dropping it.', substr($this->what, 6), $count)
            : sprintf('Column %s has %d non-null value(s); requireEmpty: true forbids dropping it.', substr($this->what, 7), $count);
    }

    /** @return array{sql: string, what: string} */
    public function toArray(): array
    {
        return ['sql' => $this->sql, 'what' => $this->what];
    }
}
