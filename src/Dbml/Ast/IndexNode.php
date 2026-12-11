<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/** @internal */
final readonly class IndexNode
{
    /** @param non-empty-list<IndexColumn> $columns */
    public function __construct(
        public array $columns,
        public Settings $settings,
        public int $line,
        public int $column,
    ) {
    }
}
