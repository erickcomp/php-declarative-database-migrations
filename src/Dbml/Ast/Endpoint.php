<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * One side of a relationship: [schema.]table.column or [schema.]table.(a, b).
 *
 * @internal
 */
final readonly class Endpoint
{
    /** @param non-empty-list<string> $columns */
    public function __construct(
        public ?string $schema,
        public string $table,
        public array $columns,
    ) {
    }

    public function text(): string
    {
        return ($this->schema !== null ? $this->schema . '.' : '') . $this->table . '.'
            . (count($this->columns) === 1 ? $this->columns[0] : '(' . implode(', ', $this->columns) . ')');
    }
}
