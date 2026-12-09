<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

use Closure;

/**
 * How existing rows get a value when a NOT NULL column is added, or when an
 * existing column becomes NOT NULL.
 *
 * - A literal (scalar or null-free value) is applied as a temporary DEFAULT, which most
 *   engines add without rewriting the table, and the DEFAULT is dropped afterwards.
 * - A {@see Sql} expression is applied with UPDATE ... WHERE column IS NULL, in batches
 *   when the table has a single integer primary key.
 * - A closure receives each row (as an associative array) and returns the value.
 */
final readonly class Backfill
{
    public const int DEFAULT_BATCH_SIZE = 5000;

    private function __construct(
        public BackfillKind $kind,
        public mixed $value,
        public int $batchSize,
    ) {
    }

    public static function from(mixed $value, int $batchSize = self::DEFAULT_BATCH_SIZE): self
    {
        if ($batchSize < 1) {
            throw new DefinitionException('Backfill batch size must be at least 1.');
        }

        return match (true) {
            $value instanceof Sql => new self(BackfillKind::Expression, $value, $batchSize),
            $value instanceof Closure => new self(BackfillKind::Callback, $value, $batchSize),
            $value === null => throw new DefinitionException('A backfill value cannot be null: the column is NOT NULL.'),
            is_scalar($value) || $value instanceof \BackedEnum => new self(
                BackfillKind::Literal,
                $value instanceof \BackedEnum ? $value->value : $value,
                $batchSize,
            ),
            default => throw new DefinitionException(sprintf(
                'Unsupported backfill value of type %s: use a scalar, Sql::raw() or a closure.',
                get_debug_type($value),
            )),
        };
    }
}
