<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

final readonly class Index
{
    /** @param non-empty-list<string> $columns */
    public function __construct(
        public IndexKind $kind,
        public array $columns,
        public ?string $name = null,
    ) {
    }
}
