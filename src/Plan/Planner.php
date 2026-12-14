<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\ColumnDiff;
use Doctrine\DBAL\Schema\Comparator;
use Doctrine\DBAL\Schema\ComparatorConfig;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Table as DbalTable;
use Doctrine\DBAL\Schema\TableDiff;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Config\UndeclaredPolicy;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\Names;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\TableBuilder;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Backfill;
use ErickComp\DeclarativeDatabaseMigrations\Definition\BackfillKind;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Column;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Sql;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Naming\IdentifierNamer;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatchPlanner;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatchTable;

/**
 * Compares the declared schema with the live database and builds a {@see Plan}.
 *
 * Each existing table goes through up to four states, and each pair of consecutive
 * states becomes a step: current → (renames) → expand → finalize → final.
 *  - expand: declared structure, with dropped columns still present and NOT NULL
 *    columns that need a backfill still nullable (or with a temporary default);
 *  - finalize: backfilled columns become NOT NULL, temporary defaults go away;
 *  - final: dropped columns (and what depends on them) go away.
 */
final class Planner
{
    private AbstractPlatform $platform;
    private Comparator $comparator;
    private TableBuilder $builder;
    private SkipDestructive $skip;
    /** @var list<string> descriptions of the destructive steps left out */
    private array $skipped = [];
    /** @var array<string, true> lower-cased objects (table, table.column) that destructive steps touch */
    private array $destructiveObjects = [];
    /** @var list<string> drops declared with requireEmpty: true whose object holds data now */
    private array $notEmpty = [];

    public function __construct(
        private readonly Connection $connection,
        private readonly Config $config = new Config(),
    ) {
    }

    /** @param SkipDestructive|null $skip destructive steps to leave out (they stay pending) */
    public function plan(Database $database, ?DateTimeImmutable $now = null, ?SkipDestructive $skip = null): Plan
    {
        $now ??= new DateTimeImmutable();

        $this->skip               = $skip ?? SkipDestructive::none();
        $this->skipped            = [];
        $this->destructiveObjects = [];
        $this->notEmpty           = [];

        $schemaManager = $this->prepare();

        /** @var array<string, DbalTable> $current */
        $current = [];

        foreach ($schemaManager->introspectTables() as $table) {
            $name = Names::table($table);

            if (! $this->config->ignore->matchesTable($name)) {
                $current[strtolower($name)] = $table;
            }
        }

        $schemaHash = SchemaFingerprint::of($current, $this->config->ignore);

        $steps    = [];
        $warnings = [];
        $notices  = [];
        $problems = [];
        $handled  = [];
        /** @var list<array{Table, string}> $created */
        $created = [];

        // Table renames first: everything after works on the new names.
        foreach ($database->tables() as $definition) {
            $previous = array_filter(
                $definition->previousNames,
                static fn (string $old): bool => $database->getTable($old) === null,
            );
            $old = self::renameSource($previous, $current, $definition->name, 'Table', $definition->name, $problems);

            if ($old === null) {
                continue;
            }

            $steps[] = new Step(
                Phase::Rename,
                $definition->name,
                sprintf('rename table %s to %s', Names::table($current[$old]), $definition->name),
                [$this->platform->getRenameTableSQL(Names::table($current[$old]), $definition->name)],
            );

            $current[strtolower($definition->name)] = $current[$old]->edit()->setUnquotedName($definition->name)->create();
            unset($current[$old]);
        }

        foreach ($database->tables() as $definition) {
            $key           = strtolower($definition->name);
            $handled[$key] = true;

            if (! isset($current[$key])) {
                $created[] = [$definition, $definition->name];

                continue;
            }

            $tablePlan = $this->planTable($definition, $definition->name, $current[$key]);
            array_push($steps, ...$tablePlan->steps);
            array_push($warnings, ...$tablePlan->warnings);
            array_push($problems, ...$tablePlan->problems);
            array_push($this->notEmpty, ...$tablePlan->notEmpty);
        }

        foreach ($database->splitTables() as $splitTable) {
            $existing = [];

            foreach ($current as $key => $table) {
                $name        = Names::table($table);
                $instanceKey = $splitTable->pattern->keyOf($name);

                if ($instanceKey === null || isset($handled[$key])) {
                    continue;
                }

                $handled[$key]          = true;
                $existing[$instanceKey] = true;

                if ($splitTable->isFrozen($instanceKey)) {
                    continue;
                }

                $tablePlan = $this->planTable($splitTable->template, $name, $table);

                if ($splitTable->evolves($instanceKey, $now)) {
                    array_push($steps, ...$tablePlan->steps);
                    array_push($warnings, ...$tablePlan->warnings);
                    array_push($problems, ...$tablePlan->problems);
                    array_push($this->notEmpty, ...$tablePlan->notEmpty);
                } elseif ($tablePlan->steps !== []) {
                    $notices[] = sprintf(
                        '%s differs from the template of split table "%s" and is kept as it is (evolve: %s).',
                        $name,
                        $splitTable->name,
                        $splitTable->evolve->describe(),
                    );
                }
            }

            foreach ($splitTable->requiredKeys($now) as $instanceKey) {
                if (! isset($existing[$instanceKey])) {
                    $created[] = [$splitTable->template, $splitTable->pattern->nameFor($instanceKey)];
                }
            }
        }

        foreach ($this->sortForCreation($created) as [$definition, $name]) {
            $table   = $this->builder->build($definition, $name, excludeColumns: self::deprecatedColumns($definition));
            $steps[] = new Step(Phase::Create, $name, 'create table ' . $name, $this->platform->getCreateTableSQL($table));
        }

        foreach ($database->droppedTables() as $name) {
            $key = strtolower($name);

            if (! isset($current[$key])) {
                continue;
            }

            $handled[$key] = true;

            if ($this->skipped($name, 'drop table ' . $name)) {
                continue;
            }

            $checks = [];

            if ($database->tableDropRequiresEmpty($name)) {
                $checks[] = $this->emptinessCheck(EmptinessCheck::forTable($this->connection, Names::table($current[$key])), $this->notEmpty);
            }

            $steps[] = new Step(
                Phase::Drop,
                $name,
                'drop table ' . $name . ($checks === [] ? '' : ' (requireEmpty)'),
                [$this->platform->getDropTableSQL(Names::table($current[$key]))],
                destructive: true,
                checks: $checks,
            );
        }

        foreach ($current as $key => $table) {
            if (isset($handled[$key])) {
                continue;
            }

            $name = Names::table($table);

            switch ($this->config->undeclaredTables) {
                case UndeclaredPolicy::Report:
                    $warnings[] = sprintf(
                        'Table %s exists but is not declared. Declare it, add it to "ignore", or drop it with dropTable().',
                        $name,
                    );
                    break;
                case UndeclaredPolicy::Fail:
                    $problems[] = sprintf('Table %s exists but is not declared.', $name);
                    break;
                case UndeclaredPolicy::Prune:
                    if ($this->skipped($name, 'drop undeclared table ' . $name)) {
                        break;
                    }

                    $steps[] = new Step(
                        Phase::Drop,
                        $name,
                        sprintf('drop undeclared table %s', $name),
                        [$this->platform->getDropTableSQL($name)],
                        destructive: true,
                    );
                    break;
            }
        }

        foreach ($this->skip->names as $object) {
            if (! isset($this->destructiveObjects[$object])) {
                $problems[] = sprintf(
                    '"%s" was given to skip, but the plan has no destructive step on it (use a table name, or table.column).',
                    $object,
                );
            }
        }

        if ($database->dataPatches() !== []) {
            $patches = (new DataPatchPlanner(new DataPatchTable($this->connection, $this->config->patchesTable)))
                ->plan($database->dataPatches());
            array_push($steps, ...$patches['steps']);
            array_push($notices, ...$patches['notices']);
            array_push($problems, ...$patches['problems']);
        }

        // A pending data patch that runs before the drops may be what empties the object: then
        // the check on apply, which runs after the patch, decides.
        $patchBeforeDrops = array_any(
            $steps,
            static fn (Step $step): bool => $step->phase === Phase::PatchBeforeSchema || $step->phase === Phase::PatchBeforeDrops,
        );

        foreach ($this->notEmpty as $message) {
            if ($patchBeforeDrops) {
                $warnings[] = $message . ' A pending data patch runs before the drop; apply checks again after it and stops if it is still not empty.';
            } else {
                $problems[] = $message;
            }
        }

        if ($problems !== []) {
            throw PlanningException::withProblems($problems);
        }

        array_push($notices, ...$database->notices());

        return new Plan($steps, $warnings, $notices, $schemaHash, $this->skipped);
    }

    /**
     * What a plan would change in an existing table to match $definition, as step descriptions;
     * empty when the table already matches. Used to report split table instances that differ
     * from their template.
     *
     * @return list<string>
     */
    public function differences(Table $definition, string $name, DbalTable $current): array
    {
        $this->prepare();
        $this->skip = SkipDestructive::none();

        return array_map(static fn (Step $step): string => $step->description, $this->planTable($definition, $name, $current)->steps);
    }

    /** The CREATE TABLE step of a new table built from $definition (deprecated columns left out). */
    public function createStep(Table $definition, string $name): Step
    {
        $this->prepare();
        $table = $this->builder->build($definition, $name, excludeColumns: self::deprecatedColumns($definition));

        return new Step(Phase::Create, $name, 'create table ' . $name, $this->platform->getCreateTableSQL($table));
    }

    private function prepare(): \Doctrine\DBAL\Schema\AbstractSchemaManager
    {
        $this->platform   = $this->connection->getDatabasePlatform();
        $schemaManager    = $this->connection->createSchemaManager();
        $this->comparator = $schemaManager->createComparator(new ComparatorConfig(
            detectRenamedColumns: false,
            detectRenamedIndexes: false,
            reportModifiedIndexes: false,
        ));
        $this->builder = new TableBuilder(
            $this->platform,
            new IdentifierNamer($this->platform instanceof AbstractMySQLPlatform ? 64 : 63),
        );

        return $schemaManager;
    }

    /**
     * Which previous name to rename from, if any: the most recent one that still exists, when
     * the current name does not. Both existing, or several previous names existing, is a problem.
     *
     * @param array<int, string> $previous previous names, oldest first
     * @param array<string, mixed> $existing keyed by lower-cased name
     * @param list<string> $problems
     *
     * @return string|null lower-cased name to rename from
     */
    private static function renameSource(array $previous, array $existing, string $name, string $kind, string $label, array &$problems): ?string
    {
        $found = [];

        foreach (array_reverse(array_values($previous)) as $old) {
            if (isset($existing[strtolower($old)])) {
                $found[strtolower($old)] = $old;
            }
        }

        if ($found === []) {
            return null;
        }

        if (isset($existing[strtolower($name)])) {
            $problems[] = sprintf(
                '%s %s is declared as renamed from "%s", but both exist.',
                $kind,
                $label,
                implode('", "', $found),
            );

            return null;
        }

        if (count($found) > 1) {
            $problems[] = sprintf(
                '%s %s has several previous names that exist at the same time: "%s".',
                $kind,
                $label,
                implode('", "', $found),
            );

            return null;
        }

        return array_key_first($found);
    }

    private function planTable(Table $definition, string $name, DbalTable $current): TablePlan
    {
        $result = new TablePlan();

        // Column renames, each as its own step.
        $currentColumns = Names::columnsByName($current);

        foreach ($definition->columns() as $column) {
            $previous = array_filter(
                $column->previousNames,
                static fn (string $old): bool => ! $definition->hasColumn($old),
            );
            $old = self::renameSource($previous, $currentColumns, $column->name, 'Column', $name . '.' . $column->name, $result->problems);

            if ($old === null) {
                continue;
            }

            $renamed = $current->edit()
                ->renameColumnByUnquotedName(Names::column($currentColumns[$old]), $column->name)
                ->create();

            $result->steps[] = new Step(
                Phase::Rename,
                $name,
                sprintf('rename column %s.%s to %s', $name, Names::column($currentColumns[$old]), $column->name),
                $this->platform->getAlterTableSQL($this->comparator->compareTables($current, $renamed)),
                blocking: $this->platform instanceof SQLitePlatform,
            );

            $current        = $renamed;
            $currentColumns = Names::columnsByName($current);
        }

        // Columns in the database that the definition does not declare.
        $exclude = [];

        foreach ($definition->columns() as $column) {
            if ($column->deprecated && ! isset($currentColumns[strtolower($column->name)])) {
                $exclude[] = strtolower($column->name);
            }
        }

        $keptColumns    = [];
        $droppedColumns = [];
        $ignoredColumns = [];
        $contractChecks = [];

        foreach ($currentColumns as $key => $column) {
            if ($definition->hasColumn($key)) {
                continue;
            }

            $columnName = Names::column($column);

            if ($definition->isColumnDropped($key)) {
                if ($this->skipped($name . '.' . $columnName, sprintf('drop column %s.%s', $name, $columnName))) {
                    $keptColumns[]        = $column;
                    $ignoredColumns[$key] = true;

                    continue;
                }

                $droppedColumns[$key] = $column;

                if ($definition->columnDropRequiresEmpty($key)) {
                    $contractChecks[] = $this->emptinessCheck(
                        EmptinessCheck::forColumn($this->connection, $name, $columnName),
                        $result->notEmpty,
                        $column->getNotnull()
                            ? ' It is NOT NULL, so every row has a value: declare it ->deprecated() (nullable) and clear it first, then drop it.'
                            : '',
                    );
                }

                continue;
            }

            if ($this->config->ignore->matchesColumn($name, $columnName)) {
                $keptColumns[]        = $column;
                $ignoredColumns[$key] = true;

                continue;
            }

            switch ($this->config->undeclaredColumns) {
                case UndeclaredPolicy::Report:
                    $keptColumns[]      = $column;
                    $result->warnings[] = sprintf(
                        'Column %s.%s exists but is not declared. Declare it, ignore it, or remove it with dropColumn().',
                        $name,
                        $columnName,
                    );
                    break;
                case UndeclaredPolicy::Fail:
                    $keptColumns[]      = $column;
                    $result->problems[] = sprintf('Column %s.%s exists but is not declared.', $name, $columnName);
                    break;
                case UndeclaredPolicy::Prune:
                    if ($this->skipped($name . '.' . $columnName, sprintf('drop undeclared column %s.%s', $name, $columnName))) {
                        $keptColumns[]        = $column;
                        $ignoredColumns[$key] = true;
                        break;
                    }

                    $droppedColumns[$key] = $column;
                    break;
            }
        }

        // Indexes and foreign keys in the database that the definition does not declare.
        $declared             = $this->builder->build($definition, $name, excludeColumns: $exclude);
        $declaredIndexes      = [];
        $declaredForeignKeys  = [];
        $keptIndexes          = [];
        $keptForeignKeys      = [];
        $contractIndexes      = [];
        $contractForeignKeys  = [];

        foreach ($declared->getIndexes() as $index) {
            $declaredIndexes[strtolower(Names::index($index))] = true;
        }

        foreach ($declared->getForeignKeys() as $foreignKey) {
            $declaredForeignKeys[strtolower(Names::foreignKey($foreignKey))] = true;
        }

        foreach ($current->getIndexes() as $index) {
            if (Names::isPrimaryIndex($current, $index) || isset($declaredIndexes[strtolower(Names::index($index))])) {
                continue;
            }

            $columns = array_map(strtolower(...), Names::indexColumns($index));

            if (array_intersect($columns, array_keys($droppedColumns)) !== []) {
                $contractIndexes[] = $index;
            } elseif (array_intersect($columns, array_keys($ignoredColumns)) !== []) {
                $keptIndexes[] = $index;
            } elseif ($this->keepUndeclared($this->config->undeclaredIndexes, $result, sprintf('Index %s on %s', Names::index($index), $name))) {
                $keptIndexes[] = $index;
            }
        }

        foreach ($current->getForeignKeys() as $foreignKey) {
            if (isset($declaredForeignKeys[strtolower(Names::foreignKey($foreignKey))])) {
                continue;
            }

            $columns = array_map(strtolower(...), Names::foreignKeyColumns($foreignKey));

            if (array_intersect($columns, array_keys($droppedColumns)) !== []) {
                $contractForeignKeys[] = $foreignKey;
            } elseif (array_intersect($columns, array_keys($ignoredColumns)) !== []) {
                $keptForeignKeys[] = $foreignKey;
            } elseif ($this->keepUndeclared($this->config->undeclaredForeignKeys, $result, sprintf('Foreign key %s on %s', Names::foreignKey($foreignKey), $name))) {
                $keptForeignKeys[] = $foreignKey;
            }
        }

        // NOT NULL columns that need values for existing rows.
        $overrides = [];
        $dataSteps = [];
        $hasRows   = null;

        foreach ($definition->columns() as $column) {
            $key = strtolower($column->name);

            if (in_array($key, $exclude, true) || ! $column->isNotNull() || $column->autoIncrement) {
                continue;
            }

            $existing = $currentColumns[$key] ?? null;

            if ($existing === null) {
                if ($column->hasDefault || ! ($hasRows ??= $this->hasRows($name))) {
                    continue;
                }

                if ($column->backfill === null) {
                    $result->problems[] = sprintf(
                        'Column %s.%s is new, NOT NULL and without a default, and the table has rows. Add ->backfill(value) or ->default(value).',
                        $name,
                        $column->name,
                    );

                    continue;
                }

                if ($column->backfill->kind === BackfillKind::Literal) {
                    $overrides[$key] = $this->builder->column($column)->edit()
                        ->setDefaultValue($column->backfill->value)
                        ->create();

                    continue;
                }
            } else {
                if ($existing->getNotnull()) {
                    continue;
                }

                $nulls = $this->countNulls($name, Names::column($existing));

                if ($nulls === 0) {
                    continue;
                }

                if ($column->backfill === null) {
                    $result->problems[] = sprintf(
                        'Column %s.%s becomes NOT NULL, but %d rows hold NULL. Add ->backfill(value).',
                        $name,
                        $column->name,
                        $nulls,
                    );

                    continue;
                }
            }

            $overrides[$key] = $this->builder->column($column)->edit()->setNotNull(false)->create();
            $dataSteps[]     = $this->backfillStep($name, $column, $column->backfill, Names::primaryKeyColumns($current));
        }

        $retainedColumns = [...$keptColumns, ...array_values($droppedColumns)];
        $retainedIndexes = [...$keptIndexes, ...$contractIndexes];
        $retainedKeys    = [...$keptForeignKeys, ...$contractForeignKeys];

        // Narrowing changes (type, length, precision): destructive, so they can be skipped.
        $kept = [];

        foreach ($this->comparator->compareTables($current, $this->builder->build($definition, $name, excludeColumns: $exclude))->getChangedColumns() as $columnDiff) {
            if (! self::narrows($columnDiff)) {
                continue;
            }

            $columnName = Names::column($columnDiff->getOldColumn());

            if ($this->skipped($name . '.' . $columnName, sprintf('narrow column %s.%s', $name, $columnName))) {
                $kept[strtolower($columnName)] = $columnDiff->getOldColumn();
            }
        }

        $overrides = [...$overrides, ...$kept];

        $expand    = $this->builder->build($definition, $name, $overrides, $retainedColumns, $retainedIndexes, $retainedKeys, $exclude);
        $finalized = $this->builder->build($definition, $name, $kept, $retainedColumns, $retainedIndexes, $retainedKeys, $exclude);
        $final     = $this->builder->build($definition, $name, $kept, $keptColumns, $keptIndexes, $keptForeignKeys, $exclude);

        $this->addAlterStep($result, Phase::Expand, $name, $current, $expand);
        array_push($result->steps, ...$dataSteps);
        $this->addAlterStep($result, Phase::Finalize, $name, $expand, $finalized, fromIsPlanned: true);
        $this->addAlterStep($result, Phase::Contract, $name, $finalized, $final, fromIsPlanned: true, checks: $contractChecks);

        return $result;
    }

    /**
     * Records that a destructive step touches $object, and whether it is left out.
     */
    private function skipped(string $object, string $description): bool
    {
        $this->destructiveObjects[strtolower($object)] = true;

        if (! $this->skip->skips($object)) {
            return false;
        }

        $this->skipped[] = $description;

        return true;
    }

    private function keepUndeclared(UndeclaredPolicy $policy, TablePlan $result, string $what): bool
    {
        return match ($policy) {
            UndeclaredPolicy::Report => (function () use ($result, $what): bool {
                $result->warnings[] = $what . ' exists but is not declared.';

                return true;
            })(),
            UndeclaredPolicy::Fail => (function () use ($result, $what): bool {
                $result->problems[] = $what . ' exists but is not declared.';

                return true;
            })(),
            UndeclaredPolicy::Prune => false,
        };
    }

    /**
     * @param bool $fromIsPlanned $from is a state the plan creates, not the introspected table.
     *                            SQL Server needs introspected default constraint names to alter
     *                            or drop defaults, so there the statements are computed at apply
     *                            time, against the live table.
     * @param list<EmptinessCheck> $checks run on apply before the step
     */
    private function addAlterStep(
        TablePlan $result,
        Phase $phase,
        string $name,
        DbalTable $from,
        DbalTable $to,
        bool $fromIsPlanned = false,
        array $checks = [],
    ): void {
        $diff = $this->comparator->compareTables($from, $to);

        if ($diff->isEmpty()) {
            return;
        }

        $description = sprintf('alter table %s: %s', $name, self::describe($diff));
        $destructive = self::isDestructive($diff);
        $blocking    = $this->platform instanceof SQLitePlatform && self::needsRebuildOnSqlite($diff);

        if (! $fromIsPlanned || ! $this->platform instanceof SQLServerPlatform) {
            $result->steps[] = new Step($phase, $name, $description, $this->platform->getAlterTableSQL($diff), $destructive, $blocking, checks: $checks);

            return;
        }

        try {
            $preview = $this->platform->getAlterTableSQL($diff);
        } catch (\InvalidArgumentException) {
            $preview = ['-- statements computed at apply time from the live table (SQL Server default constraints)'];
        }

        $result->steps[] = new Step(
            $phase,
            $name,
            $description,
            $preview,
            $destructive,
            $blocking,
            action: static function (Connection $connection) use ($name, $to): void {
                $schemaManager = $connection->createSchemaManager();
                $comparator    = $schemaManager->createComparator(new ComparatorConfig(false, false, false));
                $diff          = $comparator->compareTables($schemaManager->introspectTableByUnquotedName($name), $to);

                if ($diff->isEmpty()) {
                    return;
                }

                foreach ($connection->getDatabasePlatform()->getAlterTableSQL($diff) as $sql) {
                    $connection->executeStatement($sql);
                }
            },
            checks: $checks,
        );
    }

    /** @param list<string> $primaryKey */
    private function backfillStep(string $table, Column $column, Backfill $backfill, array $primaryKey): Step
    {
        $quotedTable  = $this->connection->quoteSingleIdentifier($table);
        $quotedColumn = $this->connection->quoteSingleIdentifier($column->name);
        $description  = sprintf('backfill %s.%s', $table, $column->name);

        if ($backfill->kind === BackfillKind::Literal) {
            return new Step(
                Phase::Backfill,
                $table,
                $description,
                [sprintf('UPDATE %s SET %s = ? WHERE %s IS NULL', $quotedTable, $quotedColumn, $quotedColumn)],
                params: [[$backfill->value]],
                types: [[$column->type]],
            );
        }

        if ($backfill->kind === BackfillKind::Expression) {
            $expression = $backfill->value instanceof Sql ? $backfill->value->expression : '';
            $runner     = new BackfillRunner($table, $column->name, $primaryKey, $backfill->batchSize, $column->type);

            return new Step(
                Phase::Backfill,
                $table,
                $description,
                [sprintf(
                    'UPDATE %s SET %s = %s WHERE %s IS NULL%s',
                    $quotedTable,
                    $quotedColumn,
                    $expression,
                    $quotedColumn,
                    $runner->canBatchByRange() ? sprintf(' -- in batches of %d by %s', $backfill->batchSize, $primaryKey[0]) : '',
                )],
                action: static fn (Connection $connection) => $runner->runExpression($connection, $expression),
            );
        }

        if ($primaryKey === []) {
            throw PlanningException::withProblems([sprintf(
                'Column %s.%s uses a PHP backfill, which needs a primary key on %s.',
                $table,
                $column->name,
                $table,
            )]);
        }

        $runner   = new BackfillRunner($table, $column->name, $primaryKey, $backfill->batchSize, $column->type);
        $callback = $backfill->value;
        assert($callback instanceof \Closure);

        return new Step(
            Phase::Backfill,
            $table,
            $description . ' (PHP callback)',
            [sprintf('-- PHP callback over rows where %s IS NULL, %d rows per batch', $column->name, $backfill->batchSize)],
            action: static fn (Connection $connection) => $runner->runCallback($connection, $callback),
        );
    }

    /**
     * Counts what the drop would lose now; when that is not zero, the message goes to $notEmpty
     * and planning fails (or warns, see plan()). The check runs again on apply.
     *
     * @param list<string> $notEmpty
     */
    private function emptinessCheck(EmptinessCheck $check, array &$notEmpty, string $hint = ''): EmptinessCheck
    {
        $count = $check->count($this->connection);

        if ($count !== 0) {
            $notEmpty[] = $check->describeFailure($count) . $hint;
        }

        return $check;
    }

    private function hasRows(string $table): bool
    {
        $sql = $this->platform->modifyLimitQuery('SELECT 1 FROM ' . $this->connection->quoteSingleIdentifier($table), 1);

        return $this->connection->fetchOne($sql) !== false;
    }

    private function countNulls(string $table, string $column): int
    {
        return (int) $this->connection->fetchOne(sprintf(
            'SELECT COUNT(*) FROM %s WHERE %s IS NULL',
            $this->connection->quoteSingleIdentifier($table),
            $this->connection->quoteSingleIdentifier($column),
        ));
    }

    /** @return list<string> */
    private static function deprecatedColumns(Table $definition): array
    {
        $columns = [];

        foreach ($definition->columns() as $column) {
            if ($column->deprecated) {
                $columns[] = strtolower($column->name);
            }
        }

        return $columns;
    }

    /**
     * New tables in foreign key order: referenced tables first. Cycles keep declaration order.
     *
     * @param list<array{Table, string}> $created
     *
     * @return list<array{Table, string}>
     */
    private function sortForCreation(array $created): array
    {
        $byName = [];

        foreach ($created as $entry) {
            $byName[strtolower($entry[1])] = $entry;
        }

        $sorted  = [];
        $state   = [];
        $visit   = function (string $key) use (&$visit, &$sorted, &$state, $byName): void {
            if (isset($state[$key])) {
                return;
            }

            $state[$key] = true;

            foreach ($byName[$key][0]->foreignKeys as $foreignKey) {
                $referenced = strtolower((string) $foreignKey->referencedTable);

                if ($referenced !== $key && isset($byName[$referenced])) {
                    $visit($referenced);
                }
            }

            $sorted[] = $byName[$key];
        };

        foreach (array_keys($byName) as $key) {
            $visit($key);
        }

        return $sorted;
    }

    /** @internal Also used by schema-from-db to report what it could not reproduce. */
    public static function describe(TableDiff $diff): string
    {
        $parts = [];

        foreach ($diff->getAddedColumns() as $column) {
            $parts[] = 'add column ' . Names::column($column);
        }

        foreach ($diff->getChangedColumns() as $columnDiff) {
            $parts[] = $columnDiff->hasNameChanged()
                ? sprintf('rename column %s to %s', Names::column($columnDiff->getOldColumn()), Names::column($columnDiff->getNewColumn()))
                : 'modify column ' . Names::column($columnDiff->getNewColumn())
                    . ($columnDiff->getOldColumn()->getNotnull() && ! $columnDiff->getNewColumn()->getNotnull() ? ' (now nullable)' : '');
        }

        foreach ($diff->getDroppedColumns() as $column) {
            $parts[] = 'drop column ' . Names::column($column);
        }

        foreach ($diff->getAddedIndexes() as $index) {
            $parts[] = 'add index ' . Names::index($index);
        }

        foreach ($diff->getDroppedIndexes() as $index) {
            $parts[] = 'drop index ' . Names::index($index);
        }

        foreach ($diff->getAddedForeignKeys() as $foreignKey) {
            $parts[] = 'add foreign key ' . Names::foreignKey($foreignKey);
        }

        foreach ($diff->getDroppedForeignKeys() as $foreignKey) {
            $parts[] = 'drop foreign key ' . ($foreignKey instanceof ForeignKeyConstraint ? Names::foreignKey($foreignKey) : (string) $foreignKey);
        }

        return $parts === [] ? 'change table options' : implode(', ', $parts);
    }

    private static function isDestructive(TableDiff $diff): bool
    {
        if ($diff->getDroppedColumns() !== []) {
            return true;
        }

        foreach ($diff->getChangedColumns() as $columnDiff) {
            if (self::narrows($columnDiff)) {
                return true;
            }
        }

        return false;
    }

    private static function narrows(ColumnDiff $diff): bool
    {
        $old = $diff->getOldColumn();
        $new = $diff->getNewColumn();

        if ($diff->hasTypeChanged()) {
            return true;
        }

        if ($diff->hasLengthChanged() && $new->getLength() !== null && ($old->getLength() === null || $new->getLength() < $old->getLength())) {
            return true;
        }

        if ($diff->hasPrecisionChanged() && ($new->getPrecision() ?? 0) < ($old->getPrecision() ?? 0)) {
            return true;
        }

        return $diff->hasScaleChanged() && $new->getScale() < $old->getScale();
    }

    private static function needsRebuildOnSqlite(TableDiff $diff): bool
    {
        return $diff->getChangedColumns() !== []
            || $diff->getDroppedColumns() !== []
            || $diff->getAddedForeignKeys() !== []
            || $diff->getDroppedForeignKeys() !== [];
    }
}
