<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

final readonly class GenerationOptions
{
    /**
     * @param list<string> $tables   only these tables: exact names, globs or /regex/ (all when empty)
     * @param list<string> $families family patterns to use, such as log_{year}, instead of guessing them
     * @param bool         $guessFamilies look for families on their own
     */
    public function __construct(
        public array $tables = [],
        public array $families = [],
        public bool $guessFamilies = true,
    ) {
    }
}
