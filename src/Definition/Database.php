<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

use Closure;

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
    /** @var array<string, TableFamily> keyed by lower-cased family name */
    private array $families = [];
    /** @var array<string, string> lower-cased name => name */
    private array $droppedTables = [];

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

        $table = new Table($name);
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
     * A family of tables sharing one structure, such as log_{year}.
     *
     * @param Closure(Table): void $definition
     */
    public function family(string $name, string $pattern, Closure $definition): TableFamily
    {
        $key = strtolower($name);

        if (isset($this->families[$key])) {
            throw new DefinitionException(sprintf('Family "%s" is defined twice.', $name));
        }

        $template = new Table($name);
        $definition($template);

        return $this->families[$key] = new TableFamily($name, $pattern, $template);
    }

    /** Declares that tables must not exist. Idempotent. */
    public function dropTable(string ...$names): void
    {
        foreach ($names as $name) {
            if (isset($this->tables[strtolower($name)])) {
                throw new DefinitionException(sprintf('Table "%s" is both defined and dropped.', $name));
            }

            $this->droppedTables[strtolower($name)] = $name;
        }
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

    /** @return list<TableFamily> */
    public function families(): array
    {
        return array_values($this->families);
    }

    /** @return list<string> */
    public function droppedTables(): array
    {
        return array_values($this->droppedTables);
    }

    public function familyOf(string $tableName): ?TableFamily
    {
        foreach ($this->families as $family) {
            if ($family->pattern->keyOf($tableName) !== null) {
                return $family;
            }
        }

        return null;
    }

    public function validate(): void
    {
        foreach ($this->tables as $table) {
            $table->validate();

            if ($this->familyOf($table->name) !== null) {
                throw new DefinitionException(sprintf(
                    'Table "%s" matches the pattern of family "%s"; declare it in only one place.',
                    $table->name,
                    $this->familyOf($table->name)?->name,
                ));
            }
        }

        foreach ($this->families as $family) {
            $family->template->validate();
        }
    }
}
