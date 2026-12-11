<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Definition;

/**
 * A declared column. Built fluently from {@see Table}; read by the planner.
 *
 * Type names are Doctrine DBAL type names (string, text, integer, bigint, boolean,
 * decimal, datetime_immutable, json, guid...).
 */
final class Column
{
    public private(set) ?int $length = null;
    public private(set) ?int $precision = null;
    public private(set) ?int $scale = null;
    public private(set) bool $unsigned = false;
    public private(set) bool $fixed = false;
    public private(set) bool $nullable;
    public private(set) bool $hasDefault = false;
    public private(set) mixed $default = null;
    public private(set) bool $defaultIsCurrentTimestamp = false;
    public private(set) bool $autoIncrement = false;
    public private(set) ?string $comment = null;
    public private(set) ?string $charset = null;
    public private(set) ?string $collation = null;
    /** @var list<string> */
    public private(set) array $values = [];
    /** @var list<string> names the column had before, oldest first */
    public private(set) array $previousNames = [];
    /** The most recent previous name. */
    public ?string $renamedFrom {
        get => $this->previousNames === [] ? null : $this->previousNames[array_key_last($this->previousNames)];
    }
    public private(set) bool $deprecated = false;
    public private(set) ?Backfill $backfill = null;

    public function __construct(
        private readonly Table $table,
        public readonly string $name,
        public readonly string $type,
    ) {
        if ($name === '') {
            throw new DefinitionException(sprintf('Table "%s" has a column without a name.', $table->name));
        }

        $this->nullable = $table->nullableByDefault;
    }

    public function length(?int $length): self
    {
        $this->length = $length;

        return $this;
    }

    public function precision(int $precision, int $scale = 0): self
    {
        $this->precision = $precision;
        $this->scale     = $scale;

        return $this;
    }

    public function unsigned(bool $unsigned = true): self
    {
        $this->unsigned = $unsigned;

        return $this;
    }

    public function fixed(bool $fixed = true): self
    {
        $this->fixed = $fixed;

        return $this;
    }

    /** The opposite of nullable(); needed when columns are nullable by default. */
    public function notNull(): self
    {
        return $this->nullable(false);
    }

    public function nullable(bool $nullable = true): self
    {
        $this->nullable = $nullable;

        return $this;
    }

    public function default(mixed $value): self
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }

        $this->hasDefault                = true;
        $this->default                   = $value;
        $this->defaultIsCurrentTimestamp = false;

        return $this;
    }

    public function useCurrent(): self
    {
        $this->hasDefault                = true;
        $this->default                   = null;
        $this->defaultIsCurrentTimestamp = true;

        return $this;
    }

    public function autoIncrement(bool $autoIncrement = true): self
    {
        $this->autoIncrement = $autoIncrement;

        return $this;
    }

    public function comment(?string $comment): self
    {
        $this->comment = $comment;

        return $this;
    }

    public function charset(?string $charset): self
    {
        $this->charset = $charset;

        return $this;
    }

    public function collation(?string $collation): self
    {
        $this->collation = $collation;

        return $this;
    }

    /** @param list<string> $values */
    public function values(array $values): self
    {
        $this->values = $values;

        return $this;
    }

    /**
     * The column used to be called $oldName. When only the old column exists, the plan
     * renames it; when only the new one exists, nothing happens; when both exist, planning fails.
     *
     * Several names, oldest first, keep the whole history: renamedFrom('craeted_at', 'created_at').
     * A database that still has any of them is renamed straight to the current name. A previous
     * name that another declared column uses today is not considered.
     */
    public function renamedFrom(string ...$oldNames): self
    {
        foreach ($oldNames as $oldName) {
            if (strcasecmp($oldName, $this->name) === 0) {
                throw new DefinitionException(sprintf('Column "%s.%s" cannot be renamed from itself.', $this->table->name, $this->name));
            }

            if (! in_array($oldName, $this->previousNames, true)) {
                $this->previousNames[] = $oldName;
            }
        }

        return $this;
    }

    /**
     * First step of a column removal: the column stays in the database but becomes nullable,
     * so code that no longer writes it keeps working. Remove it later with {@see Table::dropColumn()}.
     */
    public function deprecated(bool $deprecated = true): self
    {
        $this->deprecated = $deprecated;

        return $this;
    }

    /**
     * Value for existing rows when this NOT NULL column is added or becomes NOT NULL.
     *
     * @param scalar|\BackedEnum|Sql|\Closure(array<string, mixed>): mixed $value
     */
    public function backfill(mixed $value, int $batchSize = Backfill::DEFAULT_BATCH_SIZE): self
    {
        $this->backfill = Backfill::from($value, $batchSize);

        return $this;
    }

    public function unique(?string $indexName = null): self
    {
        $this->table->unique([$this->name], $indexName);

        return $this;
    }

    public function index(?string $indexName = null): self
    {
        $this->table->index([$this->name], $indexName);

        return $this;
    }

    public function primary(): self
    {
        $this->table->primary([$this->name]);

        return $this;
    }

    /**
     * Shortcut for a foreign key on this column, Laravel style:
     * $t->foreignId('user_id')->constrained() references users.id.
     */
    public function constrained(?string $table = null, string $column = 'id'): ForeignKey
    {
        $table ??= self::guessReferencedTable($this->name);

        return $this->table->foreign([$this->name])->references([$column])->on($table);
    }

    /** True when the column is NOT NULL in its final state. */
    public function isNotNull(): bool
    {
        if ($this->deprecated) {
            return false;
        }

        return ! $this->nullable || in_array(strtolower($this->name), array_map(strtolower(...), $this->table->primaryKey ?? []), true);
    }

    private static function guessReferencedTable(string $column): string
    {
        if (! str_ends_with($column, '_id')) {
            throw new DefinitionException(sprintf(
                'Cannot guess the referenced table of column "%s"; pass it to constrained().',
                $column,
            ));
        }

        $singular = substr($column, 0, -3);

        return match (true) {
            str_ends_with($singular, 'y') && ! preg_match('/[aeiou]y$/', $singular) => substr($singular, 0, -1) . 'ies',
            str_ends_with($singular, 's'), str_ends_with($singular, 'x'), str_ends_with($singular, 'ch'), str_ends_with($singular, 'sh') => $singular . 'es',
            default => $singular . 's',
        };
    }
}
