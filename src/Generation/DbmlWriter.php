<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

use ErickComp\DeclarativeDatabaseMigrations\Definition\Column;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\IndexKind;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Definition\SplitTable;

/**
 * Writes a {@see Database} as one DBML file: the diagram first, then an @ddm block with what
 * DBML cannot say (split tables, platform options, charset and collation, fulltext indexes).
 *
 * @internal
 */
final class DbmlWriter
{
    /** @param bool $explicitNullability write "null" on nullable columns too */
    public function __construct(private readonly bool $explicitNullability = false)
    {
    }

    /** @var list<string> enum blocks */
    private array $enums = [];
    /** @var list<string> Ref lines */
    private array $refs = [];
    /** @var list<string> @ddm Table sections */
    private array $extras = [];

    /** @param list<string> $comments lines written as // comments at the top */
    public function write(Database $database, array $comments = []): string
    {
        $this->enums  = [];
        $this->refs   = [];
        $this->extras = [];

        $tables = [];

        foreach ($database->tables() as $table) {
            $tables[] = $this->table($table, $table->name);
        }

        $splitTables = [];

        foreach ($database->splitTables() as $splitTable) {
            $tables[]   = $this->table($splitTable->template, $splitTable->pattern->pattern);
            $splitTables[] = $this->splitTable($splitTable);
        }

        $out = '';

        foreach ($comments as $comment) {
            $out .= '// ' . $comment . "\n";
        }

        if ($out !== '') {
            $out .= "\n";
        }

        foreach ($this->enums as $enum) {
            $out .= $enum . "\n\n";
        }

        $out .= implode("\n\n", $tables) . "\n";

        if ($this->refs !== []) {
            $out .= "\n" . implode("\n", $this->refs) . "\n";
        }

        $ddm = [...$this->extras, ...$splitTables];

        if ($ddm !== []) {
            $out .= "\n/* @ddm\n" . implode("\n\n", $ddm) . "\n*/\n";
        }

        return $out;
    }

    private function table(Table $table, string $name): string
    {
        $primary   = $table->primaryKey ?? [];
        $singlePk  = count($primary) === 1 ? strtolower($primary[0]) : null;
        $unique    = [];
        $lines     = [];
        $indexes   = [];
        $fulltext  = [];
        $options   = [];

        foreach ($table->indexes as $index) {
            if ($index->kind === IndexKind::Unique && count($index->columns) === 1 && $index->name === null && ! isset($unique[strtolower($index->columns[0])])) {
                $unique[strtolower($index->columns[0])] = true;

                continue;
            }

            $columns  = count($index->columns) === 1 ? self::name($index->columns[0]) : '(' . implode(', ', array_map(self::name(...), $index->columns)) . ')';
            $settings = [];

            if ($index->kind === IndexKind::Unique) {
                $settings[] = 'unique';
            }

            if ($index->kind === IndexKind::Fulltext) {
                $settings[] = 'fulltext';
            }

            if ($index->name !== null) {
                $settings[] = 'name: ' . self::string($index->name);
            }

            $line = (count($index->columns) === 1 ? '(' . $columns . ')' : $columns) . ($settings === [] ? '' : ' [' . implode(', ', $settings) . ']');

            if ($index->kind === IndexKind::Fulltext) {
                $fulltext[] = $line;
            } else {
                $indexes[] = $line;
            }
        }

        if (count($primary) > 1) {
            array_unshift($indexes, '(' . implode(', ', array_map(self::name(...), $primary)) . ') [pk]');
        }

        foreach ($table->columns() as $column) {
            $key      = strtolower($column->name);
            $settings = [];

            if ($key === $singlePk) {
                $settings[] = 'pk';
            }

            if ($column->autoIncrement) {
                $settings[] = 'increment';
            }

            if ($key !== $singlePk && $column->isNotNull()) {
                $settings[] = 'not null';
            } elseif ($this->explicitNullability && ! $column->isNotNull()) {
                $settings[] = 'null';
            }

            if (isset($unique[$key])) {
                $settings[] = 'unique';
            }

            if ($column->defaultIsCurrentTimestamp) {
                $settings[] = 'default: `now()`';
            } elseif ($column->hasDefault) {
                $settings[] = 'default: ' . self::value($column->default);
            }

            if ($column->comment !== null && $column->comment !== '') {
                $settings[] = 'note: ' . self::string($column->comment);
            }

            $lines[] = sprintf('  %s %s%s', self::name($column->name), $this->type($column, $name), $settings === [] ? '' : ' [' . implode(', ', $settings) . ']');

            $columnOptions = [];

            if ($column->charset !== null) {
                $columnOptions[] = 'charset: ' . self::string($column->charset);
            }

            if ($column->collation !== null) {
                $columnOptions[] = 'collation: ' . self::string($column->collation);
            }

            if ($columnOptions !== []) {
                $options[] = sprintf('    %s [%s]', self::name($column->name), implode(', ', $columnOptions));
            }
        }

        if ($indexes !== []) {
            $lines[] = '';
            $lines[] = '  indexes {';

            foreach ($indexes as $index) {
                $lines[] = '    ' . $index;
            }

            $lines[] = '  }';
        }

        foreach ($table->foreignKeys as $foreignKey) {
            $columns    = count($foreignKey->columns) === 1 ? self::name($foreignKey->columns[0]) : '(' . implode(', ', array_map(self::name(...), $foreignKey->columns)) . ')';
            $referenced = count($foreignKey->referencedColumns) === 1 ? self::name($foreignKey->referencedColumns[0]) : '(' . implode(', ', array_map(self::name(...), $foreignKey->referencedColumns)) . ')';
            $settings   = [];

            if ($foreignKey->onDelete !== 'NO ACTION') {
                $settings[] = 'delete: ' . strtolower($foreignKey->onDelete);
            }

            if ($foreignKey->onUpdate !== 'NO ACTION') {
                $settings[] = 'update: ' . strtolower($foreignKey->onUpdate);
            }

            $this->refs[] = sprintf(
                'Ref%s: %s.%s > %s.%s%s',
                $foreignKey->name !== null ? ' ' . self::name($foreignKey->name) : '',
                self::name($name),
                $columns,
                self::name((string) $foreignKey->referencedTable),
                $referenced,
                $settings === [] ? '' : ' [' . implode(', ', $settings) . ']',
            );
        }

        $header = 'Table ' . self::name($name) . ($table->comment !== null && $table->comment !== '' ? ' [note: ' . self::string($table->comment) . ']' : '');

        // What DBML cannot say goes to the @ddm block.
        $extra = [];

        if ($options !== []) {
            $extra[] = "  options {\n" . implode("\n", $options) . "\n  }";
        }

        if ($fulltext !== []) {
            $extra[] = "  indexes {\n" . implode("\n", array_map(static fn (string $l): string => '    ' . $l, $fulltext)) . "\n  }";
        }

        foreach ($table->platformOptions as $platform => $values) {
            $settings = [];

            foreach ($values as $option => $value) {
                $settings[] = $option . ': ' . self::value($value);
            }

            if ($settings !== []) {
                $extra[] = sprintf('  platform %s [%s]', $platform, implode(', ', $settings));
            }
        }

        if ($extra !== []) {
            $this->extras[] = 'Table ' . self::name($name) . " {\n" . implode("\n", $extra) . "\n}";
        }

        return $header . " {\n" . implode("\n", $lines) . "\n}";
    }

    private function type(Column $column, string $table): string
    {
        $type = match ($column->type) {
            'string'               => $column->length === null
                ? ($column->fixed ? 'char' : 'string')
                : sprintf('%s(%d)', $column->fixed ? 'char' : 'varchar', $column->length),
            'text'                 => match ($column->length) {
                null       => 'text',
                255        => 'tinytext',
                16777215   => 'mediumtext',
                4294967295 => 'longtext',
                default    => sprintf('text(%d)', $column->length),
            },
            'integer'              => 'int',
            'bigint'               => 'bigint',
            'smallint'             => 'smallint',
            'boolean'              => 'boolean',
            'decimal'              => sprintf('decimal(%d, %d)', $column->precision ?? 10, $column->scale ?? 0),
            'float'                => 'float',
            'smallfloat'           => 'real',
            'date_immutable'       => 'date',
            'time_immutable'       => 'time',
            'datetime_immutable'   => 'datetime',
            'datetimetz_immutable' => 'timestamptz',
            'json'                 => 'json',
            'guid'                 => 'uuid',
            'blob'                 => 'blob',
            'binary'               => sprintf('%s(%d)', $column->fixed ? 'binary' : 'varbinary', $column->length ?? 255),
            'enum'                 => $this->enum($table, $column),
            default                => $column->type . ($column->length !== null ? sprintf('(%d)', $column->length) : ''),
        };

        if ($column->unsigned) {
            return '"' . $type . ' unsigned"';
        }

        return $type;
    }

    private function enum(string $table, Column $column): string
    {
        $name   = preg_replace('/[^A-Za-z0-9_]+/', '_', $table . '_' . $column->name) ?? 'enum';
        $values = array_map(static fn (string $v): string => '  ' . (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $v) === 1 ? $v : '"' . addcslashes($v, '"\\') . '"'), $column->values);

        $this->enums[] = 'enum ' . $name . " {\n" . implode("\n", $values) . "\n}";

        return $name;
    }

    private function splitTable(SplitTable $splitTable): string
    {
        $pattern  = $splitTable->pattern->pattern;
        $settings = [];
        $derived  = trim((string) preg_replace('/\{[^}]*\}.*$/', '', $pattern), '_') ?: $pattern;

        if ($splitTable->name !== $derived) {
            $settings[] = 'name: ' . self::string($splitTable->name);
        }

        if ($splitTable->ensureAhead > 0 || $splitTable->pattern->period !== \ErickComp\DeclarativeDatabaseMigrations\Definition\Period::None) {
            $settings[] = 'ensure_ahead: ' . $splitTable->ensureAhead;
        }

        if ($splitTable->frozenKeys() !== []) {
            $settings[] = 'freeze: ' . self::string(implode(', ', $splitTable->frozenKeys()));
        }

        return 'SplitTable ' . self::name($pattern) . ($settings === [] ? '' : ' [' . implode(', ', $settings) . ']');
    }

    private static function name(string $name): string
    {
        return preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 ? $name : '"' . addcslashes($name, '"\\') . '"';
    }

    private static function string(string $text): string
    {
        if (str_contains($text, "\n")) {
            return "'''" . str_replace("'''", "\\'''", $text) . "'''";
        }

        return "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], $text) . "'";
    }

    private static function value(mixed $value): string
    {
        return match (true) {
            $value === null  => 'null',
            $value === true  => 'true',
            $value === false => 'false',
            is_int($value), is_float($value) => (string) $value,
            default          => self::string((string) $value),
        };
    }
}
