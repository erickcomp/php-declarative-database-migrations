<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/** @internal */
final readonly class EnumNode
{
    /** @param list<string> $values */
    public function __construct(
        public ?string $schema,
        public string $name,
        public ?string $alias,
        public array $values,
        public int $line,
        public int $column,
    ) {
    }
}
