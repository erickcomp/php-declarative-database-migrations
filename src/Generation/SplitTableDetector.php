<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

use DateTimeImmutable;
use Doctrine\DBAL\Schema\Table as DbalTable;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\Names;
use ErickComp\DeclarativeDatabaseMigrations\Definition\NamePattern;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Period;

/**
 * Finds tables that look like instances of one splitTable: same name except for a number
 * (log_2025, log_2026; events_202611; shard_1, shard_2) and a similar structure.
 *
 * The newest instance gives the template, since by default only the current period and the
 * following ones evolve. Instances that differ from it are frozen, so the plan leaves them
 * alone and does not report them.
 */
final readonly class SplitTableDetector
{
    /** Share of column names (of both tables together) that two instances must have in common. */
    private const float MIN_SIMILARITY = 0.5;

    /**
     * @param \Closure(DbalTable): list<string> $skipColumns ignored columns of a table, lower-cased
     */
    public function __construct(
        private TableWriter $writer,
        private \Closure $skipColumns,
    ) {
    }

    /**
     * @param list<DbalTable> $tables
     * @param list<string>    $patterns patterns to use instead of guessing (--split-table)
     *
     * @return array{list<SplitTableSuggestion>, list<string>} split tables and notices
     */
    public function detect(array $tables, DateTimeImmutable $now, array $patterns = [], bool $guess = true): array
    {
        /** @var array<string, array{bool, list<DbalTable>}> $groups pattern => forced, tables */
        $groups  = [];
        $claimed = [];

        foreach ($patterns as $pattern) {
            $namePattern = new NamePattern($pattern);
            $groups[$pattern] = [true, []];

            foreach ($tables as $table) {
                $name = Names::table($table);

                if (! isset($claimed[strtolower($name)]) && $namePattern->keyOf($name) !== null) {
                    $groups[$pattern][1][]     = $table;
                    $claimed[strtolower($name)] = true;
                }
            }
        }

        if ($guess) {
            foreach ($tables as $table) {
                $name = Names::table($table);

                if (isset($claimed[strtolower($name)])) {
                    continue;
                }

                $pattern = self::guessPattern($name);

                if ($pattern !== null) {
                    $groups[$pattern] ??= [false, []];
                    $groups[$pattern][1][] = $table;
                }
            }
        }

        $splitTables = [];
        $notices  = [];
        $names    = [];

        foreach ($groups as $pattern => [$forced, $members]) {
            if ($members === [] || (! $forced && count($members) < 2)) {
                continue;
            }

            $suggestion = $this->suggest(new NamePattern($pattern), $members, $forced, $now, $names, $notices);

            if ($suggestion !== null) {
                $splitTables[]                           = $suggestion;
                $names[strtolower($suggestion->name)] = true;
            }
        }

        return [$splitTables, $notices];
    }

    /**
     * The pattern a table name would have in a split table, or null when it has no number.
     */
    public static function guessPattern(string $name): ?string
    {
        $validYear  = static fn (string $y): bool => (int) $y >= 1970 && (int) $y <= 2100;
        $validMonth = static fn (string $m): bool => (int) $m >= 1 && (int) $m <= 12;

        if (preg_match('/^(.*\D)?(\d{4})_(\d{2})(\D*)$/', $name, $m) === 1 && $validYear($m[2]) && $validMonth($m[3])) {
            $segment = '{year}_{month}';
        } elseif (preg_match('/^(.*\D)?(\d{6})(\D*)$/', $name, $m) === 1 && $validYear(substr($m[2], 0, 4)) && $validMonth(substr($m[2], 4))) {
            $segment = '{yearmonth}';
        } elseif (preg_match('/^(.*\D)?(\d{4})(\D*)$/', $name, $m) === 1 && $validYear($m[2])) {
            $segment = '{year}';
        } elseif (preg_match('/^(.*\D)?(\d+)(\D*)$/', $name, $m) === 1) {
            $segment = '{n}';
        } else {
            return null;
        }

        $prefix = $m[1] ?? '';
        $suffix = $segment === '{year}_{month}' ? ($m[4] ?? '') : ($m[3] ?? '');

        if ($prefix === '' && $suffix === '') {
            return null;
        }

        // Braces are not valid in unquoted names anyway; a name that has them cannot be a pattern.
        if (str_contains($prefix . $suffix, '{') || str_contains($prefix . $suffix, '}')) {
            return null;
        }

        return $prefix . $segment . $suffix;
    }

    /**
     * @param non-empty-list<DbalTable> $members
     * @param array<string, true>       $takenNames
     * @param list<string>              $notices
     */
    private function suggest(NamePattern $pattern, array $members, bool $forced, DateTimeImmutable $now, array $takenNames, array &$notices): ?SplitTableSuggestion
    {
        $byKey = [];

        foreach ($members as $table) {
            $byKey[(string) $pattern->keyOf(Names::table($table))] = $table;
        }

        uksort($byKey, static fn (int|string $a, int|string $b): int => self::order($pattern, (string) $a) <=> self::order($pattern, (string) $b));

        $templateKey   = (string) array_key_last($byKey);
        $templateTable = $byKey[$templateKey];
        $template      = $this->writer->write($templateTable, true, ($this->skipColumns)($templateTable));
        $templateCols  = $template->columnNames();
        $tables        = [];
        $frozen        = [];
        $excluded      = [];

        foreach ($byKey as $key => $table) {
            $key  = (string) $key;
            $name = Names::table($table);

            if ($key === $templateKey) {
                $tables[] = $name;

                continue;
            }

            $code = $this->writer->write($table, true, ($this->skipColumns)($table));

            if ($code->sameAs($template)) {
                $tables[] = $name;

                continue;
            }

            $columns = $code->columnNames();
            $shared  = count(array_intersect($columns, $templateCols));
            $all     = count(array_unique([...$columns, ...$templateCols]));

            if (! $forced && ($all === 0 || $shared / $all < self::MIN_SIMILARITY)) {
                $excluded[] = $name;

                continue;
            }

            $tables[]     = $name;
            $frozen[$key] = self::difference($columns, $templateCols);
        }

        if (! $forced && count($tables) < 2) {
            $notices[] = sprintf(
                '%s match the name pattern %s but their structures are too different for a split table; written as separate tables.',
                implode(', ', array_map(static fn (DbalTable $t): string => Names::table($t), array_values($byKey))),
                $pattern->pattern,
            );

            return null;
        }

        if ($excluded !== []) {
            $notices[] = sprintf(
                '%s %s the name pattern %s but %s too different from %s; written as separate tables.',
                implode(', ', $excluded),
                count($excluded) === 1 ? 'matches' : 'match',
                $pattern->pattern,
                count($excluded) === 1 ? 'is' : 'are',
                Names::table($templateTable),
            );
        }

        $ensureAhead = null;
        $nextTable   = null;

        if ($pattern->period !== Period::None) {
            $exists      = static fn (string $key): bool => isset($byKey[$key]);
            $ensureAhead = 0;

            if (! $exists($pattern->keyForDate($now))) {
                $nextTable = $pattern->nameFor($pattern->keyForDate($now));
                $notices[] = sprintf(
                    'Split table "%s" has no table for the current period (%s): ensureAhead(0) keeps the plan empty; ensureAhead(1) creates it on the next apply.',
                    self::splitTableName($pattern, $takenNames),
                    $nextTable,
                );
            } else {
                while ($exists($pattern->keyForDate($pattern->period->advance($now, $ensureAhead + 1)))) {
                    $ensureAhead++;
                }

                $nextTable = $pattern->nameFor($pattern->keyForDate($pattern->period->advance($now, $ensureAhead + 1)));

                if ($ensureAhead === 0) {
                    $notices[] = sprintf(
                        '%s does not exist: ensureAhead(0) keeps the plan empty; use ensureAhead(1) to create it on the next apply.',
                        $nextTable,
                    );
                }
            }
        }

        foreach ($frozen as $key => $why) {
            $notices[] = sprintf('%s differs from the template (%s). Frozen in the definition.', $pattern->nameFor((string) $key), $why);
        }

        return new SplitTableSuggestion(
            self::splitTableName($pattern, $takenNames),
            $pattern,
            Names::table($templateTable),
            $template,
            $tables,
            $frozen,
            $ensureAhead,
            $nextTable,
        );
    }

    private static function order(NamePattern $pattern, string $key): int|string
    {
        return $pattern->ordinal($key) ?? (ctype_digit($key) ? (int) $key : $key);
    }

    /** @param array<string, true> $taken */
    private static function splitTableName(NamePattern $pattern, array $taken): string
    {
        $base = trim((string) preg_replace(['/\{[^}]*\}/', '/_+/'], ['', '_'], $pattern->pattern), '_');
        $base = $base === '' ? 'split_table' : $base;
        $name = $base;

        for ($i = 2; isset($taken[strtolower($name)]); $i++) {
            $name = $base . '_' . $i;
        }

        return $name;
    }

    /**
     * @param list<string> $columns
     * @param list<string> $template
     */
    private static function difference(array $columns, array $template): string
    {
        $missing = array_values(array_diff($template, $columns));
        $extra   = array_values(array_diff($columns, $template));
        $parts   = [];

        if ($missing !== []) {
            $parts[] = sprintf('missing column%s: %s', count($missing) === 1 ? '' : 's', implode(', ', $missing));
        }

        if ($extra !== []) {
            $parts[] = sprintf('extra column%s: %s', count($extra) === 1 ? '' : 's', implode(', ', $extra));
        }

        return $parts === [] ? 'column types, indexes or keys differ' : implode('; ', $parts);
    }
}
