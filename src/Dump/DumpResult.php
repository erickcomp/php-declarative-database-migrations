<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dump;

use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;

final readonly class DumpResult
{
    /**
     * @param array<string, string>       $files       file name => PHP code
     * @param array<string, list<string>> $contents    file name => tables it declares
     * @param list<string>                $skipped     tables left out because they are already declared
     * @param list<string>                $notices
     * @param list<string>                $differences what a plan with the generated files would still change
     * @param Database                    $database    the generated definition, as the files declare it
     * @param array<string, FamilySuggestion> $families file name => family it declares
     */
    public function __construct(
        public array $files,
        public array $contents,
        public array $skipped,
        public array $notices,
        public array $differences,
        public Database $database,
        public array $families = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->files === [];
    }
}
