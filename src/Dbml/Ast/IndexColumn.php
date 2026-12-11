<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/** @internal */
final readonly class IndexColumn
{
    public function __construct(
        public string $name,
        public bool $expression = false,
        public bool $sorted = false,
    ) {
    }
}
