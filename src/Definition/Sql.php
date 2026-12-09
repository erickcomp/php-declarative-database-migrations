<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

/**
 * A raw SQL expression, used where a literal value would otherwise be quoted
 * (backfill expressions, for instance).
 */
final readonly class Sql
{
    private function __construct(public string $expression)
    {
    }

    public static function raw(string $expression): self
    {
        return new self($expression);
    }
}
