<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * "column <name> { ... }" in an @ddm block: the life of one column.
 *
 * @internal
 */
final readonly class ColumnLife
{
    /** @param list<Event> $events */
    public function __construct(
        public string $name,
        public array $events,
        public int $line,
        public int $column,
    ) {
    }
}
