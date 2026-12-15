<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

use Closure;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatch;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DeclaredPatch;
use ReflectionClass;

/**
 * Root of a schema definition. Definition files return a closure that receives it:
 *
 *     return static function (Database $s): void {
 *         $s->table('users', function (Table $t) { ... });
 *     };
 *
 * (Not named "Schema" so that it does not clash with Laravel's Schema facade.)
 */
final class Database
{
    /** @var array<string, Table> keyed by lower-cased name */
    private array $tables = [];

    /** @var array<string, SplitTable> keyed by lower-cased split table name */
    private array $splitTables = [];
    /** @var array<string, string> lower-cased name => name */
    private array $droppedTables = [];
    /** @var array<string, string> lower-cased name => name; dropped unless declared (DBML history) */
    private array $historicalDroppedTables = [];
    /** @var array<string, true> lower-cased names of dropped tables that must be empty to be dropped */
    private array $tablesRequiringEmpty = [];
    /** @var list<string> */
    private array $notices = [];
    /** @var array<string, DeclaredPatch> keyed by id */
    private array $dataPatches = [];

    /**
     * @param bool $nullableByDefault whether columns accept NULL unless they say notNull(), as in
     *                                SQL and DBML (default); false gives Laravel's rule
     */
    public function __construct(public readonly bool $nullableByDefault = true)
    {
    }

    /** @param Closure(Table): void $definition */
    public function table(string $name, Closure $definition): Table
    {
        $key = strtolower($name);

        if (isset($this->tables[$key])) {
            throw new DefinitionException(sprintf('Table "%s" is defined twice.', $name));
        }

        if (isset($this->droppedTables[$key])) {
            throw new DefinitionException(sprintf('Table "%s" is both defined and dropped.', $name));
        }

        $table = new Table($name, $this->nullableByDefault);
        $definition($table);

        return $this->tables[$key] = $table;
    }

    /**
     * Adds to a table defined elsewhere (for instance in a module, or over a DBML file).
     *
     * @param Closure(Table): void $definition
     */
    public function extend(string $name, Closure $definition): Table
    {
        $table = $this->tables[strtolower($name)] ?? throw new DefinitionException(sprintf(
            'Cannot extend table "%s": it is not defined (yet). Check the load order of the definition files.',
            $name,
        ));

        $definition($table);

        return $table;
    }

    /**
     * Tables that share one structure and a name pattern, such as log_{year} (manual partitioning).
     *
     * @param Closure(Table): void $definition
     */
    public function splitTable(string $name, string $pattern, Closure $definition): SplitTable
    {
        $key = strtolower($name);

        if (isset($this->splitTables[$key])) {
            throw new DefinitionException(sprintf('Split table "%s" is defined twice.', $name));
        }

        $template = new Table($name, $this->nullableByDefault);
        $definition($template);

        return $this->splitTables[$key] = new SplitTable($name, $pattern, $template);
    }

    /**
     * Declares that tables must not exist. Idempotent.
     *
     * With requireEmpty: true, a table is dropped only while it has no rows: planning fails
     * otherwise, and apply checks again right before the DROP.
     * Example: dropTable('old_sessions', requireEmpty: true).
     *
     * @param string|bool ...$names table names, then optionally requireEmpty: true (named argument)
     */
    public function dropTable(string|bool ...$names): void
    {
        [$names, $requireEmpty] = DropArguments::read($names, 'dropTable');

        foreach ($names as $name) {
            if (isset($this->tables[strtolower($name)])) {
                throw new DefinitionException(sprintf('Table "%s" is both defined and dropped.', $name));
            }

            $this->droppedTables[strtolower($name)] = $name;

            if ($requireEmpty) {
                $this->tablesRequiringEmpty[strtolower($name)] = true;
            }
        }
    }

    /** Whether the table is dropped only when it has no rows (requireEmpty: true). */
    public function tableDropRequiresEmpty(string $name): bool
    {
        return isset($this->tablesRequiringEmpty[strtolower($name)]);
    }

    /**
     * A table that was dropped at some point, recorded as history: it is dropped when it exists,
     * unless a table with that name is declared again (then the declaration wins, with a notice).
     */
    public function droppedTableInHistory(string|bool ...$names): void
    {
        [$names, $requireEmpty] = DropArguments::read($names, 'droppedTableInHistory');

        foreach ($names as $name) {
            $this->historicalDroppedTables[strtolower($name)] = $name;

            if ($requireEmpty) {
                $this->tablesRequiringEmpty[strtolower($name)] = true;
            }
        }
    }

    /** Something the definition wants the plan to mention. */
    public function notice(string $notice): void
    {
        $this->notices[] = $notice;
    }

    /** @return list<string> */
    public function notices(): array
    {
        $notices = $this->notices;

        foreach ($this->historicalDroppedTables as $key => $name) {
            if (isset($this->tables[$key]) || $this->splitTableOf($name) !== null) {
                $notices[] = sprintf('Table %s is recorded as dropped but is declared again; the declaration wins.', $name);
            }
        }

        foreach ($this->tables as $table) {
            foreach ($table->redeclaredColumns() as $column) {
                $notices[] = sprintf('Column %s.%s is recorded as dropped but is declared again; the declaration wins.', $table->name, $column);
            }
        }

        return $notices;
    }

    /**
     * Registers a data patch. Patch files in the "patches" paths are registered by the loader,
     * with the file name as id; in code, the hash defaults to the one of the file of its class.
     */
    public function dataPatch(string $id, DataPatch $patch, ?string $hash = null, ?string $file = null): void
    {
        if ($id === '' || mb_strlen($id) > 190) {
            throw new DefinitionException(sprintf('Data patch id "%s" must have 1 to 190 characters.', $id));
        }

        if (isset($this->dataPatches[$id])) {
            throw new DefinitionException(sprintf(
                'Data patch "%s" is defined twice%s.',
                $id,
                $file !== null && $this->dataPatches[$id]->file !== null ? sprintf(' (%s and %s)', $this->dataPatches[$id]->file, $file) : '',
            ));
        }

        if ($hash === null) {
            $classFile = (new ReflectionClass($patch))->getFileName();
            $hash      = $classFile !== false ? (string) hash_file('sha256', $classFile) : hash('sha256', $patch::class);
        }

        $this->dataPatches[$id] = new DeclaredPatch($id, $patch, $hash, $file);
    }

    /** @return array<string, DeclaredPatch> keyed by id, in the order they were registered */
    public function dataPatches(): array
    {
        return $this->dataPatches;
    }

    /** @return list<Table> */
    public function tables(): array
    {
        return array_values($this->tables);
    }

    public function getTable(string $name): ?Table
    {
        return $this->tables[strtolower($name)] ?? null;
    }

    /** @return list<SplitTable> */
    public function splitTables(): array
    {
        return array_values($this->splitTables);
    }

    /** @return list<string> */
    public function droppedTables(): array
    {
        $dropped = $this->droppedTables;

        foreach ($this->historicalDroppedTables as $key => $name) {
            if (! isset($this->tables[$key]) && $this->splitTableOf($name) === null) {
                $dropped[$key] ??= $name;
            }
        }

        return array_values($dropped);
    }

    public function splitTableOf(string $tableName): ?SplitTable
    {
        foreach ($this->splitTables as $splitTable) {
            if ($splitTable->pattern->keyOf($tableName) !== null) {
                return $splitTable;
            }
        }

        return null;
    }

    public function validate(): void
    {
        foreach ($this->tables as $table) {
            $table->validate();

            $splitTable = $this->splitTableOf($table->name);

            if ($splitTable !== null) {
                throw new DefinitionException(sprintf(
                    'Table "%s" matches the pattern of split table "%s"; declare it in only one place.',
                    $table->name,
                    $splitTable->name,
                ));
            }
        }

        foreach ($this->splitTables as $splitTable) {
            $splitTable->template->validate();
        }
    }
}
