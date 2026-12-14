<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

use ErickComp\DeclarativeDatabaseMigrations\Definition\NamePattern;

/**
 * Tables that schema-from-db writes as one splitTable: log_2024, log_2025, log_2026 as "log_{year}".
 */
final readonly class SplitTableSuggestion
{
    /**
     * @param list<string>          $tables     every table of the split table, oldest first
     * @param array<int|string, string> $frozen instance key => why it differs from the template (numeric keys become ints)
     * @param int|null              $ensureAhead null for non-periodic patterns
     * @param string|null           $nextTable  the first period that does not exist yet
     */
    public function __construct(
        public string $name,
        public NamePattern $pattern,
        public string $templateTable,
        public TableCode $template,
        public array $tables,
        public array $frozen,
        public ?int $ensureAhead,
        public ?string $nextTable,
    ) {
    }
}
