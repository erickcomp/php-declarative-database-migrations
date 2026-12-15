<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Table as DbalTable;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\Names;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Period;
use ErickComp\DeclarativeDatabaseMigrations\Definition\SplitTable;
use ErickComp\DeclarativeDatabaseMigrations\SplitTables\InstanceStatus;

/**
 * Plans for the split-tables commands: create the instances that must exist (and nothing
 * else), drop old instances, and the status of every instance.
 *
 * @internal
 */
final class SplitTablePlanner
{
    public function __construct(
        private readonly Connection $connection,
        private readonly Config $config = new Config(),
    ) {
    }

    /**
     * Creates the missing instances that the split tables require now (ensureAhead, instances()).
     * Never alters nor drops anything.
     *
     * @param list<string> $names split tables to look at; empty for all
     * @param int|null     $ahead periods ahead to create this time, instead of ensureAhead
     */
    public function creation(Database $database, array $names = [], ?int $ahead = null, ?DateTimeImmutable $now = null): Plan
    {
        $now ??= new DateTimeImmutable();

        if ($ahead !== null && $ahead < 0) {
            throw new DefinitionException('--ahead needs zero or more periods.');
        }

        $existing = $this->existingTables();
        $planner  = new Planner($this->connection, $this->config);
        $steps    = [];
        $notices  = [];

        foreach ($this->select($database, $names) as $splitTable) {
            $keys = $this->requiredKeys($splitTable, $now, $ahead);

            if ($keys === []) {
                $notices[] = sprintf(
                    'Split table "%s" requires no table: it has no ensureAhead() nor instances(); use --ahead to create periods.',
                    $splitTable->name,
                );

                continue;
            }

            foreach ($keys as $key) {
                $table = $splitTable->pattern->nameFor($key);

                if (! isset($existing[strtolower($table)])) {
                    $steps[] = $planner->createStep($splitTable->template, $table);
                }
            }
        }

        return new Plan($steps, notices: $notices, schemaHash: $this->schemaHash());
    }

    /**
     * Drops instances of one split table, by key or all older than $before. Refuses the current
     * period, later ones and any instance the definition requires, since the next apply would
     * create them again, empty.
     *
     * @param list<string> $keys
     */
    public function drop(Database $database, string $name, array $keys = [], ?string $before = null, ?DateTimeImmutable $now = null): Plan
    {
        $now ??= new DateTimeImmutable();

        if (($keys === []) === ($before === null)) {
            throw new DefinitionException('Give the instances to drop (such as 2019 2020) or --before, not both and not none.');
        }

        $splitTable = $this->select($database, [$name])[0];
        $pattern    = $splitTable->pattern;
        $existing   = $this->instances($splitTable);
        $required   = array_fill_keys($this->requiredKeys($splitTable, $now), true);
        $current    = $splitTable->currentKey($now);
        $problems   = [];

        if ($before !== null) {
            if ($pattern->period === Period::None) {
                throw new DefinitionException(sprintf('Split table "%s" is not periodic: name the instances to drop instead of --before.', $splitTable->name));
            }

            $limit = $this->ordinalOf($splitTable, $before);
            $keys  = array_values(array_filter(
                array_keys($existing),
                fn (string $key): bool => $pattern->ordinal($key) !== null && $pattern->ordinal($key) < $limit,
            ));
        }

        $steps   = [];
        $notices = [];

        foreach (array_unique($keys) as $key) {
            $key = (string) $key;

            try {
                $table = $pattern->nameFor($key);
            } catch (DefinitionException $e) {
                $problems[] = $e->getMessage();

                continue;
            }

            $key = (string) $pattern->keyOf($table);

            if (! isset($existing[$key])) {
                $problems[] = sprintf('%s does not exist.', $table);

                continue;
            }

            if ($this->config->ignore->matchesTable($table)) {
                $problems[] = sprintf('%s matches "ignore"; it is never touched.', $table);

                continue;
            }

            if (isset($required[$key]) || ($current !== null && $pattern->ordinal($key) >= $pattern->ordinal($current))) {
                $problems[] = sprintf(
                    '%s is the current period, a later one or required by the definition: the next apply would create it again, empty.',
                    $table,
                );

                continue;
            }

            $rows    = $this->rowCount($existing[$key]);
            $steps[] = new Step(
                Phase::Drop,
                $existing[$key],
                sprintf('drop table %s (%s %s)', $existing[$key], number_format($rows), $rows === 1 ? 'row' : 'rows'),
                [$this->connection->getDatabasePlatform()->getDropTableSQL($existing[$key])],
                destructive: true,
            );

            if ($splitTable->isFrozen($key)) {
                $notices[] = sprintf('%s is in freeze(); remove it from there once every database has dropped it.', $key);
            }
        }

        if ($problems !== []) {
            throw PlanningException::withProblems($problems);
        }

        if ($steps === [] && $before !== null) {
            $notices[] = sprintf('Split table "%s" has no instance before %s.', $splitTable->name, $before);
        }

        return new Plan($steps, notices: $notices, schemaHash: $this->schemaHash());
    }

    /**
     * Every existing instance and every missing required one, oldest first.
     *
     * @param list<string> $names split tables to look at; empty for all
     *
     * @return list<InstanceStatus>
     */
    public function status(Database $database, array $names = [], ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();

        $tables  = $this->introspect();
        $planner = new Planner($this->connection, $this->config);
        $result  = [];

        foreach ($this->select($database, $names) as $splitTable) {
            $pattern  = $splitTable->pattern;
            $required = array_fill_keys($this->requiredKeys($splitTable, $now), true);
            $current  = $splitTable->currentKey($now);
            $keys     = [];

            foreach ($tables as $table) {
                $key = $pattern->keyOf(Names::table($table));

                if ($key !== null && $database->getTable(Names::table($table)) === null) {
                    $keys[$key] = $table;
                }
            }

            foreach (array_keys($required) as $key) {
                $keys[(string) $key] ??= null;
            }

            uksort($keys, static fn (string $a, string $b): int => ($pattern->ordinal($a) ?? 0) <=> ($pattern->ordinal($b) ?? 0) ?: strcmp($a, $b));

            foreach ($keys as $key => $table) {
                $key    = (string) $key;
                $frozen = $splitTable->isFrozen($key);

                $result[] = new InstanceStatus(
                    $splitTable->name,
                    $table === null ? $pattern->nameFor($key) : Names::table($table),
                    $key,
                    exists: $table !== null,
                    required: isset($required[$key]),
                    frozen: $frozen,
                    evolves: $splitTable->evolves($key, $now),
                    position: match (true) {
                        $current === null                                           => InstanceStatus::OTHER,
                        $key === $current                                           => InstanceStatus::CURRENT,
                        $pattern->ordinal($key) > $pattern->ordinal($current)       => InstanceStatus::AHEAD,
                        default                                                     => InstanceStatus::PAST,
                    },
                    differences: $table === null || $frozen ? [] : $planner->differences($splitTable->template, Names::table($table), $table),
                );
            }
        }

        return $result;
    }

    /**
     * @param list<string> $names
     *
     * @return list<SplitTable>
     */
    private function select(Database $database, array $names): array
    {
        $all = $database->splitTables();

        if ($names === []) {
            if ($all === []) {
                throw new DefinitionException('The definition declares no split table.');
            }

            return $all;
        }

        $selected = [];

        foreach ($names as $name) {
            $found = null;

            foreach ($all as $splitTable) {
                if (strcasecmp($splitTable->name, $name) === 0 || $splitTable->pattern->pattern === $name) {
                    $found = $splitTable;
                }
            }

            $selected[] = $found ?? throw new DefinitionException(sprintf(
                'Unknown split table "%s"; declared: %s.',
                $name,
                $all === [] ? 'none' : implode(', ', array_map(static fn (SplitTable $s): string => $s->name, $all)),
            ));
        }

        return $selected;
    }

    /** @return list<string> */
    private function requiredKeys(SplitTable $splitTable, DateTimeImmutable $now, ?int $ahead = null): array
    {
        $keys = $splitTable->requiredKeys($now);

        if ($ahead !== null) {
            if ($splitTable->pattern->period === Period::None) {
                throw new DefinitionException(sprintf('Split table "%s" is not periodic: --ahead needs {year}, {yearmonth} or {year} and {month}.', $splitTable->name));
            }

            for ($i = 0; $i <= $ahead; $i++) {
                $keys[] = $splitTable->pattern->keyForDate($splitTable->pattern->period->advance($now, $i));
            }
        }

        $keys = array_values(array_unique($keys));
        usort($keys, static fn (string $a, string $b): int => ($splitTable->pattern->ordinal($a) ?? 0) <=> ($splitTable->pattern->ordinal($b) ?? 0) ?: strcmp($a, $b));

        return $keys;
    }

    private function ordinalOf(SplitTable $splitTable, string $key): int
    {
        $name = $splitTable->pattern->nameFor($key);

        return (int) $splitTable->pattern->ordinal((string) $splitTable->pattern->keyOf($name));
    }

    /** @return array<string, string> key => table name, for existing instances */
    private function instances(SplitTable $splitTable): array
    {
        $instances = [];

        foreach ($this->existingTables() as $name) {
            $key = $splitTable->pattern->keyOf($name);

            if ($key !== null) {
                $instances[$key] = $name;
            }
        }

        return $instances;
    }

    /** @return array<string, string> lower-cased name => name */
    private function existingTables(): array
    {
        $tables = [];

        foreach ($this->connection->createSchemaManager()->introspectTableNames() as $tableName) {
            $name                      = $tableName->getUnqualifiedName()->getValue();
            $tables[strtolower($name)] = $name;
        }

        return $tables;
    }

    /** @return list<DbalTable> tables not ignored */
    private function introspect(): array
    {
        return array_values(array_filter(
            $this->connection->createSchemaManager()->introspectTables(),
            fn (DbalTable $table): bool => ! $this->config->ignore->matchesTable(Names::table($table)),
        ));
    }

    private function rowCount(string $table): int
    {
        $platform = $this->connection->getDatabasePlatform();

        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ' . $platform->quoteSingleIdentifier($table));
    }

    private function schemaHash(): string
    {
        $tables = [];

        foreach ($this->introspect() as $table) {
            $tables[strtolower(Names::table($table))] = $table;
        }

        return SchemaFingerprint::of($tables, $this->config->ignore);
    }
}
