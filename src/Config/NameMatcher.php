<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Config;

use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;

/**
 * Matches table names ("migrations", "telescope_*", "/^tmp_\d+$/") and column names
 * written as "table.column" ("users.legacy_*").
 *
 * @internal
 */
final readonly class NameMatcher
{
    /** @var list<string> */
    private array $tableRegexes;
    /** @var list<array{string, string}> table regex, column regex */
    private array $columnRegexes;

    /** @param list<string> $patterns */
    public function __construct(public array $patterns)
    {
        $tables  = [];
        $columns = [];

        foreach ($patterns as $pattern) {
            if ($pattern === '') {
                continue;
            }

            if (self::isRegex($pattern)) {
                if (@preg_match($pattern, '') === false) {
                    throw new DefinitionException(sprintf('Invalid ignore regex %s.', $pattern));
                }

                $tables[] = $pattern;

                continue;
            }

            if (str_contains($pattern, '.')) {
                [$table, $column] = explode('.', $pattern, 2);
                $columns[]        = [self::globToRegex($table), self::globToRegex($column)];

                continue;
            }

            $tables[] = self::globToRegex($pattern);
        }

        $this->tableRegexes  = $tables;
        $this->columnRegexes = $columns;
    }

    public function matchesTable(string $table): bool
    {
        foreach ($this->tableRegexes as $regex) {
            if (preg_match($regex, $table) === 1) {
                return true;
            }
        }

        return false;
    }

    public function matchesColumn(string $table, string $column): bool
    {
        foreach ($this->columnRegexes as [$tableRegex, $columnRegex]) {
            if (preg_match($tableRegex, $table) === 1 && preg_match($columnRegex, $column) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function isRegex(string $pattern): bool
    {
        return strlen($pattern) > 2 && $pattern[0] === '/' && strrpos($pattern, '/') > 0;
    }

    private static function globToRegex(string $glob): string
    {
        $regex = strtr(preg_quote($glob, '/'), ['\*' => '.*', '\?' => '.']);

        return '/^' . $regex . '$/i';
    }
}
