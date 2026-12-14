<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;

final readonly class GenerationResult
{
    /**
     * @param array<string, string>       $files       file name => PHP code
     * @param array<string, list<string>> $contents    file name => tables it declares
     * @param list<string>                $skipped     tables left out because they are already declared
     * @param list<string>                $notices
     * @param list<string>                $differences what a plan with the generated files would still change
     * @param Database                    $database    the generated definition, as the files declare it
     * @param array<string, SplitTableSuggestion> $splitTables file name => split table it declares
     * @param list<array{list<string>, string, ?SplitTableSuggestion}> $groups tables, file, splitTable: how the
     *        summary lists them when several groups share one file (DBML); empty means one group per file
     */
    public function __construct(
        public array $files,
        public array $contents,
        public array $skipped,
        public array $notices,
        public array $differences,
        public Database $database,
        public array $splitTables = [],
        public array $groups = [],
    ) {
    }

    public function isEmpty(): bool
    {
        return $this->files === [];
    }

    /** @return list<string> files of this result that already exist in $directory */
    public function existingFiles(string $directory): array
    {
        return array_values(array_filter(
            array_keys($this->files),
            static fn (string $name): bool => file_exists(self::join($directory, $name)),
        ));
    }

    /** Writes the files to $directory, creating it when needed, and overwriting files there. */
    public function write(string $directory): void
    {
        if (! is_dir($directory) && ! @mkdir($directory, 0o777, true) && ! is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create directory %s.', $directory));
        }

        foreach ($this->files as $name => $code) {
            if (file_put_contents(self::join($directory, $name), $code) === false) {
                throw new \RuntimeException(sprintf('Cannot write %s.', self::join($directory, $name)));
            }
        }
    }

    /**
     * What a command prints after generating: which tables went to which file, the notices, and
     * whether a plan with the files is empty.
     *
     * @param (\Closure(string): string)|null $displayPath shortens the path of a file for display
     *
     * @return list<string>
     */
    public function summary(string $directory, ?\Closure $displayPath = null): array
    {
        $displayPath ??= static fn (string $path): string => $path;
        $count         = array_sum(array_map(count(...), $this->contents));
        $lines         = [sprintf('Read %d table%s.', $count, $count === 1 ? '' : 's')];

        $groups = $this->groups;

        if ($groups === []) {
            foreach ($this->contents as $name => $tables) {
                $groups[] = [$tables, $name, $this->splitTables[$name] ?? null];
            }
        }

        foreach ($groups as [$tables, $name, $splitTable]) {
            $lines[] = sprintf(
                '  %-40s -> %s%s',
                implode(', ', $tables),
                $displayPath(self::join($directory, $name)),
                $splitTable === null ? '' : sprintf('  (suggested split table "%s", pattern %s)', $splitTable->name, $splitTable->pattern->pattern),
            );
        }

        if ($this->notices !== []) {
            $lines[] = 'Notices:';

            foreach ($this->notices as $notice) {
                $lines[] = '  - ' . $notice;
            }
        }

        if ($this->differences !== []) {
            $lines[] = 'The files do not reproduce everything; a plan would still do:';

            foreach ($this->differences as $difference) {
                $lines[] = '  - ' . $difference;
            }

            return $lines;
        }

        $lines[] = 'A plan with these files shows no changes. Review them before committing.';

        return $lines;
    }

    private static function join(string $directory, string $name): string
    {
        return rtrim($directory, '/\\') . '/' . $name;
    }
}
