<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/** @internal */
final readonly class ColumnNode
{
    public function __construct(
        public string $name,
        public TypeRef $type,
        public Settings $settings,
        public int $line,
        public int $column,
    ) {
    }
}
