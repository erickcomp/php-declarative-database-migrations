<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

/**
 * A declared table, with a Laravel Blueprint-like API.
 */
final class Table
{
    /** @var array<string, Column> keyed by lower-cased name */
    private array $columns = [];
    /** @var list<Index> */
    public private(set) array $indexes = [];
    /** @var list<ForeignKey> */
    public private(set) array $foreignKeys = [];
    /** @var list<string>|null */
    public private(set) ?array $primaryKey = null;
    /** @var array<string, bool> lower-cased name => whether the column must be empty to be dropped */
    private array $droppedColumns = [];
    /** @var array<string, bool> same, for drops recorded as history (dropped unless declared, DBML) */
    private array $historicalDroppedColumns = [];
    /** @var list<string> names the table had before, oldest first */
    public private(set) array $previousNames = [];
    /** The most recent previous name. */
    public ?string $renamedFrom {
        get => $this->previousNames === [] ? null : $this->previousNames[array_key_last($this->previousNames)];
    }
    public private(set) ?string $comment = null;
    /** @var array<string, array<string, mixed>> platform family => options */
    public private(set) array $platformOptions = [];

    /**
     * @param bool $nullableByDefault whether columns accept NULL unless they say notNull()
     *                                (SQL's and DBML's rule); false gives Laravel's rule, where
     *                                columns are NOT NULL unless they say nullable()
     */
    public function __construct(public readonly string $name, public readonly bool $nullableByDefault = true)
    {
        if ($name === '') {
            throw new DefinitionException('A table needs a name.');
        }
    }

    // ---------------------------------------------------------------- columns

    public function column(string $name, string $type): Column
    {
        $key = strtolower($name);

        if (isset($this->columns[$key])) {
            throw new DefinitionException(sprintf('Column "%s.%s" is declared twice.', $this->name, $name));
        }

        if (isset($this->droppedColumns[$key])) {
            throw new DefinitionException(sprintf('Column "%s.%s" is both declared and dropped.', $this->name, $name));
        }

        return $this->columns[$key] = new Column($this, $name, $type);
    }

    /** Auto-increment unsigned bigint primary key. */
    public function id(string $name = 'id'): Column
    {
        $column = $this->column($name, 'bigint')->unsigned()->autoIncrement()->notNull();
        $this->primary([$name]);

        return $column;
    }

    public function increments(string $name): Column
    {
        $column = $this->column($name, 'integer')->unsigned()->autoIncrement()->notNull();
        $this->primary([$name]);

        return $column;
    }

    public function string(string $name, int $length = 255): Column
    {
        return $this->column($name, 'string')->length($length);
    }

    public function char(string $name, int $length = 255): Column
    {
        return $this->column($name, 'string')->length($length)->fixed();
    }

    public function text(string $name): Column
    {
        return $this->column($name, 'text');
    }

    public function integer(string $name): Column
    {
        return $this->column($name, 'integer');
    }

    public function unsignedInteger(string $name): Column
    {
        return $this->integer($name)->unsigned();
    }

    public function bigInteger(string $name): Column
    {
        return $this->column($name, 'bigint');
    }

    public function unsignedBigInteger(string $name): Column
    {
        return $this->bigInteger($name)->unsigned();
    }

    public function smallInteger(string $name): Column
    {
        return $this->column($name, 'smallint');
    }

    public function boolean(string $name): Column
    {
        return $this->column($name, 'boolean');
    }

    public function decimal(string $name, int $precision = 8, int $scale = 2): Column
    {
        return $this->column($name, 'decimal')->precision($precision, $scale);
    }

    public function float(string $name): Column
    {
        return $this->column($name, 'float');
    }

    public function date(string $name): Column
    {
        return $this->column($name, 'date_immutable');
    }

    public function time(string $name): Column
    {
        return $this->column($name, 'time_immutable');
    }

    public function dateTime(string $name): Column
    {
        return $this->column($name, 'datetime_immutable');
    }

    /** Alias of {@see dateTime()}, for readability in definitions. */
    public function dateTimeImmutable(string $name): Column
    {
        return $this->dateTime($name);
    }

    public function dateTimeTz(string $name): Column
    {
        return $this->column($name, 'datetimetz_immutable');
    }

    public function json(string $name): Column
    {
        return $this->column($name, 'json');
    }

    public function uuid(string $name): Column
    {
        return $this->column($name, 'guid');
    }

    public function binary(string $name, ?int $length = null): Column
    {
        return $this->column($name, $length === null ? 'blob' : 'binary')->length($length);
    }

    /** Unsigned bigint meant to reference another table's id. */
    public function foreignId(string $name): Column
    {
        return $this->unsignedBigInteger($name);
    }

    /** Nullable created_at and updated_at. */
    public function timestamps(): void
    {
        $this->dateTime('created_at')->nullable();
        $this->dateTime('updated_at')->nullable();
    }

    public function softDeletes(string $name = 'deleted_at'): Column
    {
        return $this->dateTime($name)->nullable();
    }

    // ------------------------------------------------------- indexes and keys

    /** @param list<string>|string $columns */
    public function primary(array|string $columns): void
    {
        $columns = self::columnList($columns);

        if ($this->primaryKey !== null && $this->primaryKey !== $columns) {
            throw new DefinitionException(sprintf('Table "%s" declares two primary keys.', $this->name));
        }

        $this->primaryKey = $columns;
    }

    /** @param list<string>|string $columns */
    public function index(array|string $columns, ?string $name = null): void
    {
        $this->indexes[] = new Index(IndexKind::Index, self::columnList($columns), $name);
    }

    /** @param list<string>|string $columns */
    public function unique(array|string $columns, ?string $name = null): void
    {
        $this->indexes[] = new Index(IndexKind::Unique, self::columnList($columns), $name);
    }

    /** @param list<string>|string $columns */
    public function fullText(array|string $columns, ?string $name = null): void
    {
        $this->indexes[] = new Index(IndexKind::Fulltext, self::columnList($columns), $name);
    }

    /** @param list<string>|string $columns */
    public function foreign(array|string $columns, ?string $name = null): ForeignKey
    {
        return $this->foreignKeys[] = new ForeignKey(self::columnList($columns), $name);
    }

    // ------------------------------------------------------ evolution helpers

    /**
     * Declares that the columns must not exist. Idempotent: when a column is already
     * gone the step disappears from the plan, so the line can stay until every
     * environment has applied it.
     *
     * With requireEmpty: true, a column is dropped only while it holds no value other than
     * NULL: planning fails otherwise, and apply checks again right before the DROP.
     * Example: dropColumn('old_hash', requireEmpty: true).
     *
     * @param string|bool ...$names column names, then optionally requireEmpty: true (named argument)
     */
    public function dropColumn(string|bool ...$names): void
    {
        [$names, $requireEmpty] = DropArguments::read($names, 'dropColumn');

        foreach ($names as $name) {
            $key = strtolower($name);

            if (isset($this->columns[$key])) {
                throw new DefinitionException(sprintf('Column "%s.%s" is both declared and dropped.', $this->name, $name));
            }

            $this->droppedColumns[$key] = $requireEmpty;
        }
    }

    /**
     * The table used to be called $oldNames (oldest first). A database that still has any of
     * them is renamed straight to the current name.
     */
    public function renamedFrom(string ...$oldNames): self
    {
        foreach ($oldNames as $oldName) {
            if (strcasecmp($oldName, $this->name) === 0) {
                throw new DefinitionException(sprintf('Table "%s" cannot be renamed from itself.', $this->name));
            }

            if (! in_array($oldName, $this->previousNames, true)) {
                $this->previousNames[] = $oldName;
            }
        }

        return $this;
    }

    /**
     * A column that was dropped at some point, recorded as history: it is dropped when it exists,
     * unless the table declares a column with that name again (then the declaration wins).
     */
    public function droppedColumnInHistory(string|bool ...$names): void
    {
        [$names, $requireEmpty] = DropArguments::read($names, 'droppedColumnInHistory');

        foreach ($names as $name) {
            $this->historicalDroppedColumns[strtolower($name)] = $requireEmpty;
        }
    }

    /** @return list<string> lower-cased names of history drops that a declared column overrides */
    public function redeclaredColumns(): array
    {
        return array_values(array_filter(
            array_keys($this->historicalDroppedColumns),
            fn (string $key): bool => isset($this->columns[$key]),
        ));
    }

    public function comment(?string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    /**
     * Options applied only on one database family: mysql (also MariaDB), postgresql,
     * sqlite or sqlserver. Example: forPlatform('mysql', engine: 'InnoDB', charset: 'utf8mb4').
     */
    public function forPlatform(string $platform, mixed ...$options): self
    {
        $platform = strtolower($platform);

        if (! in_array($platform, ['mysql', 'postgresql', 'sqlite', 'sqlserver'], true)) {
            throw new DefinitionException(sprintf('Unknown platform "%s" in table "%s".', $platform, $this->name));
        }

        $this->platformOptions[$platform] = array_merge($this->platformOptions[$platform] ?? [], $options);

        return $this;
    }

    // ---------------------------------------------------------------- readers

    /** @return list<Column> */
    public function columns(): array
    {
        return array_values($this->columns);
    }

    public function getColumn(string $name): ?Column
    {
        return $this->columns[strtolower($name)] ?? null;
    }

    public function hasColumn(string $name): bool
    {
        return isset($this->columns[strtolower($name)]);
    }

    public function isColumnDropped(string $name): bool
    {
        $key = strtolower($name);

        return isset($this->droppedColumns[$key])
            || (isset($this->historicalDroppedColumns[$key]) && ! isset($this->columns[$key]));
    }

    /** Whether the column is dropped only when it holds no value (requireEmpty: true). */
    public function columnDropRequiresEmpty(string $name): bool
    {
        $key = strtolower($name);

        if (isset($this->droppedColumns[$key])) {
            return $this->droppedColumns[$key];
        }

        return ! isset($this->columns[$key]) && ($this->historicalDroppedColumns[$key] ?? false);
    }

    /** @return list<string> lower-cased names */
    public function droppedColumns(): array
    {
        $dropped = $this->droppedColumns;

        foreach ($this->historicalDroppedColumns as $key => $_) {
            if (! isset($this->columns[$key])) {
                $dropped[$key] = true;
            }
        }

        return array_keys($dropped);
    }

    public function validate(): void
    {
        if ($this->columns === []) {
            throw new DefinitionException(sprintf('Table "%s" has no columns.', $this->name));
        }

        foreach ($this->columns as $column) {
            if ($column->backfill !== null && ! $column->deprecated && ! $column->isNotNull()) {
                throw new DefinitionException(sprintf(
                    'Column "%s.%s" has a backfill but accepts NULL; add notNull(), or remove the backfill.',
                    $this->name,
                    $column->name,
                ));
            }
        }

        $referenced = $this->primaryKey ?? [];

        foreach ($this->indexes as $index) {
            array_push($referenced, ...$index->columns);
        }

        foreach ($this->foreignKeys as $foreignKey) {
            array_push($referenced, ...$foreignKey->columns);
        }

        foreach ($referenced as $column) {
            if (! $this->hasColumn($column)) {
                throw new DefinitionException(sprintf(
                    'Table "%s" references column "%s" in a key or index, but does not declare it.',
                    $this->name,
                    $column,
                ));
            }
        }

        foreach ($this->foreignKeys as $foreignKey) {
            if ($foreignKey->referencedTable === null) {
                throw new DefinitionException(sprintf(
                    'Foreign key on %s(%s) has no referenced table; call on().',
                    $this->name,
                    implode(', ', $foreignKey->columns),
                ));
            }
        }
    }

    /**
     * @param list<string>|string $columns
     *
     * @return non-empty-list<string>
     */
    private static function columnList(array|string $columns): array
    {
        $columns = array_values((array) $columns);

        if ($columns === []) {
            throw new DefinitionException('An index or key needs at least one column.');
        }

        return $columns;
    }
}
