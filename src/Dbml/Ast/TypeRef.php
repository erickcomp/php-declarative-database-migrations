<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * A column type as written: varchar(255), "bigint unsigned", decimal(10, 2), core.status.
 *
 * @internal
 */
final readonly class TypeRef
{
    /** @param list<string> $args */
    public function __construct(
        public string $name,
        public array $args = [],
        public bool $array = false,
    ) {
    }

    public function text(): string
    {
        return $this->name . ($this->args === [] ? '' : '(' . implode(', ', $this->args) . ')') . ($this->array ? '[]' : '');
    }
}
