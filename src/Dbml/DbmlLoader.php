<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Types\Type;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\ColumnLife;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\ColumnNode;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\DdmTable;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Document;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Endpoint;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Event;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\IndexNode;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Ref;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Setting;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Settings;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\TableNode;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\TypeRef;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast\Value;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Column;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Evolve;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Sql;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;

/**
 * Adds what a DBML file declares to a {@see Database}: the diagram (tables, refs, enums,
 * partials) and the @ddm blocks (history, options, split tables, drops).
 *
 * Columns follow DBML: nullable unless "not null" or "pk".
 */
final class DbmlLoader
{
    private const array PLATFORMS = ['mysql', 'postgresql', 'sqlite', 'sqlserver'];

    private string $file;
    private Document $document;
    /** @var array<string, list<string>> lower-cased enum name or alias => values */
    private array $enums = [];
    /** @var array<string, string> lower-cased alias => table name */
    private array $aliases = [];
    /** @var array<string, Table> lower-cased name => table defined or extended by this file */
    private array $tables = [];

    /** @param bool $explicitNullability every column must say "null" or "not null" (pk counts as not null) */
    public function __construct(private readonly bool $explicitNullability = false)
    {
    }

    public function loadFile(string $path, Database $database): void
    {
        $source = file_get_contents($path);

        if ($source === false) {
            throw new DefinitionException(sprintf('Cannot read %s.', $path));
        }

        $this->load($source, $path, $database);
    }

    public function load(string $source, string $file, Database $database): void
    {
        $this->file     = $file;
        $this->document = (new Parser($file))->parse($source);
        $this->enums    = [];
        $this->aliases  = [];
        $this->tables   = [];

        foreach ($this->document->enums as $enum) {
            $this->checkSchema($enum->schema, $enum->line, $enum->column);
            $this->enums[strtolower($enum->name)] = $enum->values;

            if ($enum->alias !== null) {
                $this->enums[strtolower($enum->alias)] = $enum->values;
            }
        }

        /** @var array<string, DdmTable> $extras */
        $extras = [];

        foreach ($this->document->ddmTables as $extra) {
            $key = strtolower($extra->name);

            if (isset($extras[$key])) {
                throw $this->error($extra->line, $extra->column, sprintf('Table %s appears twice in the @ddm blocks of this file.', $extra->name));
            }

            $extras[$key] = $extra;
        }

        /** @var array<string, array{string, Settings, int, int}> $splitTableOptions */
        $splitTableOptions = [];

        foreach ($this->document->splitTables as $splitTable) {
            $splitTableOptions[strtolower($splitTable[0])] = $splitTable;
        }

        foreach ($this->document->tables as $node) {
            $this->checkSchema($node->schema, $node->line, $node->column);

            if ($node->alias !== null) {
                $this->aliases[strtolower($node->alias)] = $node->name;
            }

            $extra = $extras[strtolower($node->name)] ?? null;
            unset($extras[strtolower($node->name)]);

            if (str_contains($node->name, '{')) {
                $this->splitTable($node, $extra, $splitTableOptions[strtolower($node->name)] ?? null, $database);
                unset($splitTableOptions[strtolower($node->name)]);

                continue;
            }

            $define = function (Table $table) use ($node, $extra): void {
                $this->defineTable($table, $node);

                if ($extra !== null) {
                    $this->applyExtra($table, $extra);
                }
            };

            if ($extra !== null && $extra->settings->has('extend')) {
                $this->tables[strtolower($node->name)] = $this->wrap($node->line, $node->column, fn (): Table => $database->extend($node->name, $define));
            } else {
                $this->tables[strtolower($node->name)] = $this->wrap($node->line, $node->column, fn (): Table => $database->table($node->name, $define));
            }
        }

        foreach ($extras as $extra) {
            throw $this->error($extra->line, $extra->column, sprintf('@ddm Table %s has no Table %s in the diagram of this file.', $extra->name, $extra->name));
        }

        foreach ($splitTableOptions as [$pattern, , $line, $column]) {
            throw $this->error($line, $column, sprintf('Split table "%s" has no Table "%s" in the diagram of this file.', $pattern, $pattern));
        }

        foreach ($this->document->refs as $ref) {
            $this->relationship($ref, $database);
        }

        foreach ($this->document->droppedTables as $dropped) {
            $this->droppedTable($dropped, $database);
        }
    }

    // ------------------------------------------------------------------ tables

    private function defineTable(Table $table, TableNode $node): void
    {
        $columns = $this->columnsWithPartials($node);
        $primary = [];

        foreach ($columns as $column) {
            $this->column($table, $column, $primary);
        }

        if ($primary !== []) {
            $table->primary($primary);
        }

        foreach ($this->indexesWithPartials($node) as $index) {
            $this->index($table, $index, false);
        }

        $note = $node->note ?? $this->stringSetting($node->settings, 'note');

        foreach (array_reverse($node->partials) as [$partialName]) {
            $note ??= $this->partial($partialName, $node)->note ?? $this->stringSetting($this->partial($partialName, $node)->settings, 'note');
        }

        if ($note !== null) {
            $table->comment($note);
        }
    }

    /**
     * Columns of the table with the partials injected where they appear. The table's own
     * columns win; between partials, the last one injected wins.
     *
     * @return list<ColumnNode>
     */
    private function columnsWithPartials(TableNode $node): array
    {
        if ($node->partials === []) {
            return $node->columns;
        }

        $own = [];

        foreach ($node->columns as $column) {
            $own[strtolower($column->name)] = true;
        }

        $fromPartials = [];

        foreach ($node->partials as [$name]) {
            foreach ($this->partial($name, $node)->columns as $column) {
                $fromPartials[strtolower($column->name)] = $column;
            }
        }

        $result = [];
        $placed = [];

        $place = function (array $columns) use (&$result, &$placed, $own, $fromPartials): void {
            foreach ($columns as $column) {
                $key = strtolower($column->name);

                if (isset($placed[$key])) {
                    continue;
                }

                $placed[$key] = true;
                $result[]     = isset($own[$key]) ? $column : ($fromPartials[$key] ?? $column);
            }
        };

        $position = 0;

        foreach ($node->partials as [$name, $at]) {
            $place(array_slice($node->columns, $position, $at - $position));
            $position = max($position, $at);

            $partialColumns = array_filter(
                $this->partial($name, $node)->columns,
                static fn (ColumnNode $c): bool => ! isset($own[strtolower($c->name)]),
            );
            $place($partialColumns);
        }

        $place(array_slice($node->columns, $position));

        return $result;
    }

    /** @return list<IndexNode> */
    private function indexesWithPartials(TableNode $node): array
    {
        $indexes = [];

        foreach ($node->partials as [$name]) {
            array_push($indexes, ...$this->partial($name, $node)->indexes);
        }

        return [...$indexes, ...$node->indexes];
    }

    private function partial(string $name, TableNode $for): TableNode
    {
        return $this->document->partials[strtolower($name)] ?? throw $this->error(
            $for->line,
            $for->column,
            sprintf('Table %s injects ~%s, which is not a TablePartial of this file.', $for->name, $name),
        );
    }

    /** @param list<string> $primary */
    private function column(Table $table, ColumnNode $node, array &$primary): void
    {
        $column   = $this->wrap($node->line, $node->column, fn (): Column => $this->typedColumn($table, $node->name, $node->type, $node->line, $node->column));
        $settings = $node->settings;
        $pk       = $settings->has('pk') || $settings->has('primary key');

        foreach ($settings->items as $setting) {
            match ($setting->name) {
                'pk', 'primary key', 'not null', 'null', 'unique', 'increment', 'default', 'note', 'ref' => null,
                'check' => throw $this->error($setting->line, $setting->column, 'check is not supported yet (it comes with check constraints).'),
                default => null, // custom properties and visual settings
            };
        }

        if ($this->explicitNullability && ! $pk && ! $settings->has('not null') && ! $settings->has('null')) {
            throw $this->error($node->line, $node->column, sprintf(
                'Column %s must say "null" or "not null" (dbml.explicit_nullability is on).',
                $node->name,
            ));
        }

        $column->nullable(! $pk && ! $settings->has('not null'));

        if ($pk) {
            $primary[] = $node->name;
        }

        if ($settings->has('increment')) {
            $column->autoIncrement();
        }

        if ($settings->has('unique')) {
            $column->unique();
        }

        $default = $settings->get('default');

        if ($default !== null) {
            $this->default($column, $default);
        }

        $note = $this->stringSetting($settings, 'note');

        if ($note !== null) {
            $column->comment($note);
        }

        foreach ($settings->all('ref') as $setting) {
            assert($setting->ref !== null);
            $this->inlineRef($table, $node->name, $setting->ref);
        }
    }

    private function typedColumn(Table $table, string $name, TypeRef $type, int $line, int $column): Column
    {
        if ($type->array) {
            throw $this->error($line, $column, sprintf('Array types (%s) are not supported.', $type->text()));
        }

        $typeName = trim($type->name);
        $unsigned = false;

        if (preg_match('/^(.*\S)\s+unsigned$/i', $typeName, $match) === 1) {
            $typeName = $match[1];
            $unsigned = true;
        }

        if (str_contains($typeName, '.')) {
            [$schema, $typeName] = explode('.', $typeName, 2);
            $this->checkSchema($schema, $line, $column);
        }

        if (preg_match('/^(.*\S)\s*\((.*)\)$/', $typeName, $match) === 1) {
            // "decimal(10, 2) unsigned" written as one quoted name.
            $typeName = $match[1];
            $args     = array_map(trim(...), explode(',', $match[2]));
        } else {
            $args = $type->args;
        }

        $lower = strtolower(preg_replace('/\s+/', ' ', $typeName) ?? $typeName);
        $int   = static fn (int $i, ?int $default = null): ?int => isset($args[$i]) && is_numeric($args[$i]) ? (int) $args[$i] : $default;

        if (isset($this->enums[$lower])) {
            return $table->column($name, 'enum')->values($this->enums[$lower]);
        }

        $definition = match ($lower) {
            'varchar', 'nvarchar', 'character varying', 'varchar2', 'nvarchar2' => $table->string($name, $int(0, 255) ?? 255),
            // The DBAL name: without a length, the database's own (SQLite and Postgres allow none).
            'string'                                           => $table->column($name, 'string')->length($int(0)),
            'char', 'nchar', 'character'                       => $table->char($name, $int(0, 1) ?? 1),
            'text', 'ntext', 'clob'                            => $table->text($name)->length($int(0)),
            'tinytext'                                         => $table->text($name)->length(255),
            'mediumtext'                                       => $table->text($name)->length(16777215),
            'longtext'                                         => $table->text($name)->length(4294967295),
            'int', 'integer', 'int4', 'mediumint'              => $table->integer($name),
            'bigint', 'int8'                                   => $table->bigInteger($name),
            'smallint', 'int2', 'tinyint'                      => $table->smallInteger($name),
            'bool', 'boolean'                                  => $table->boolean($name),
            'decimal', 'numeric'                               => $table->decimal($name, $int(0, 10) ?? 10, $int(1, 0) ?? 0),
            'float', 'double', 'double precision', 'float8'    => $table->float($name),
            'real', 'float4'                                   => $table->column($name, 'smallfloat'),
            'date'                                             => $table->date($name),
            'time'                                             => $table->time($name),
            'datetime', 'timestamp', 'timestamp without time zone', 'datetime2' => $table->dateTime($name),
            'timestamptz', 'timestamp with time zone', 'datetimetz', 'datetimeoffset' => $table->dateTimeTz($name),
            'json', 'jsonb'                                    => $table->json($name),
            'uuid', 'uniqueidentifier'                         => $table->uuid($name),
            'blob', 'bytea', 'longblob', 'mediumblob', 'tinyblob', 'image' => $table->binary($name),
            'binary'                                           => $table->binary($name, $int(0, 1))->fixed(),
            'varbinary'                                        => $table->binary($name, $int(0, 255)),
            default                                            => null,
        };

        if ($definition === null && Type::hasType($lower)) {
            $definition = $table->column($name, $lower);

            if (isset($args[0]) && is_numeric($args[0])) {
                in_array($lower, ['decimal'], true)
                    ? $definition->precision((int) $args[0], $int(1, 0) ?? 0)
                    : $definition->length((int) $args[0]);
            }
        }

        if ($definition === null) {
            throw $this->error($line, $column, sprintf(
                'Unknown type "%s" for column %s.%s. Use a common SQL type, an Enum of this file, or a Doctrine DBAL type name.',
                $type->text(),
                $table->name,
                $name,
            ));
        }

        return $unsigned ? $definition->unsigned() : $definition;
    }

    private function default(Column $column, Setting $setting): void
    {
        $value = $setting->value;

        if ($value === null) {
            throw $this->error($setting->line, $setting->column, 'default needs a value.');
        }

        if ($value->type === Token::EXPR || $value->isWords('now') || $value->isWords('current_timestamp')) {
            $expression = strtolower(preg_replace('/\s+/', '', $value->text) ?? $value->text);

            if (in_array($expression, ['now()', 'now', 'current_timestamp', 'current_timestamp()', 'localtimestamp', 'getdate()'], true)) {
                $column->useCurrent();

                return;
            }

            throw $this->error($setting->line, $setting->column, sprintf(
                'Default expression `%s` is not supported; only the current timestamp (`now()`, `CURRENT_TIMESTAMP`) is.',
                $value->text,
            ));
        }

        $column->default($this->scalar($value, $setting));
    }

    private function scalar(Value $value, Setting $setting): int|float|string|bool|null
    {
        return match (true) {
            $value->type === Token::NUMBER => str_contains($value->text, '.') ? (float) $value->text : (int) $value->text,
            $value->isString()             => $value->text,
            $value->isWords('true')        => true,
            $value->isWords('false')       => false,
            $value->isWords('null')        => null,
            default                        => throw $this->error($setting->line, $setting->column, sprintf('Unexpected value "%s" for %s.', $value->text, $setting->name)),
        };
    }

    private function index(Table $table, IndexNode $node, bool $fromDdm): void
    {
        $columns = [];

        foreach ($node->columns as $column) {
            if ($column->expression) {
                throw $this->error($node->line, $node->column, sprintf('Index on the expression `%s` is not supported.', $column->name));
            }

            if ($column->sorted) {
                throw $this->error($node->line, $node->column, 'Index column order ([asc], [desc]) is not supported.');
            }

            $columns[] = $column->name;
        }

        $settings = $node->settings;
        $name     = $this->stringSetting($settings, 'name');
        $type     = $settings->get('type')?->value?->text;

        if ($type !== null && ! in_array(strtolower($type), ['btree', 'fulltext'], true)) {
            throw $this->error($node->line, $node->column, sprintf('Index type "%s" is not supported.', $type));
        }

        $this->wrap($node->line, $node->column, function () use ($table, $settings, $columns, $name, $type, $fromDdm): void {
            match (true) {
                $settings->has('pk')                                            => $table->primary($columns),
                $settings->has('fulltext') || strtolower((string) $type) === 'fulltext' => $fromDdm
                    ? $table->fullText($columns, $name)
                    : throw new DefinitionException('Fulltext indexes are not DBML; declare them in the @ddm block of the table.'),
                $settings->has('unique')                                        => $table->unique($columns, $name),
                default                                                         => $table->index($columns, $name),
            };
        });
    }

    // -------------------------------------------------------------- relations

    private function inlineRef(Table $table, string $column, Ref $ref): void
    {
        $this->foreignKey(new Ref(
            null,
            new Endpoint(null, $table->name, [$column]),
            $ref->operator,
            $ref->right,
            $ref->settings,
            $ref->line,
            $ref->column,
        ), null, $table);
    }

    private function relationship(Ref $ref, Database $database): void
    {
        $this->foreignKey($ref, $database, null);
    }

    /** @param Table|null $inlineTable the table carrying an inline ref (not registered yet while it is being defined) */
    private function foreignKey(Ref $ref, ?Database $database, ?Table $inlineTable): void
    {
        assert($ref->left !== null);

        [$from, $to] = match ($ref->operator) {
            '>', '-' => [$ref->left, $ref->right],
            '<'      => [$ref->right, $ref->left],
            default  => throw $this->error($ref->line, $ref->column, sprintf(
                'Many-to-many relationship %s <> %s needs a join table with two many-to-one refs.',
                $ref->left->text(),
                $ref->right->text(),
            )),
        };

        $this->checkSchema($from->schema, $ref->line, $ref->column);
        $this->checkSchema($to->schema, $ref->line, $ref->column);

        if (count($from->columns) !== count($to->columns)) {
            throw $this->error($ref->line, $ref->column, sprintf('%s and %s have a different number of columns.', $from->text(), $to->text()));
        }

        $fromName = $this->tableName($from->table);
        $toName   = $this->tableName($to->table);

        if (str_contains($toName, '{')) {
            throw $this->error($ref->line, $ref->column, sprintf('A foreign key cannot reference the split table template %s.', $toName));
        }

        $table = ($inlineTable !== null && strcasecmp($inlineTable->name, $fromName) === 0 ? $inlineTable : null)
            ?? $this->tables[strtolower($fromName)]
            ?? $database?->getTable($fromName)
            ?? $this->splitTableTemplate($fromName, $database)
            ?? throw $this->error($ref->line, $ref->column, sprintf(
                'Ref %s: table %s is not declared in this file or in a file loaded before it.',
                $ref->left->text(),
                $fromName,
            ));

        if ($inlineTable !== null && $table !== $inlineTable) {
            // "ref: < other.col" on a column: the foreign key belongs to the other table, which may come later.
            $this->document->refs[] = new Ref($ref->name, $from, '>', $to, $ref->settings, $ref->line, $ref->column);

            return;
        }

        $this->wrap($ref->line, $ref->column, function () use ($table, $from, $to, $toName, $ref): void {
            $foreignKey = $table->foreign($from->columns, $ref->name)->references($to->columns)->on($toName);
            $delete     = $ref->settings->get('delete')?->value?->text;
            $update     = $ref->settings->get('update')?->value?->text;

            if ($delete !== null) {
                $foreignKey->onDelete($delete);
            }

            if ($update !== null) {
                $foreignKey->onUpdate($update);
            }
        });
    }

    private function splitTableTemplate(string $name, ?Database $database): ?Table
    {
        foreach ($database?->splitTables() ?? [] as $splitTable) {
            if ($splitTable->pattern->pattern === $name) {
                return $splitTable->template;
            }
        }

        return null;
    }

    private function tableName(string $name): string
    {
        return $this->aliases[strtolower($name)] ?? $name;
    }

    // -------------------------------------------------------------------- @ddm

    private function applyExtra(Table $table, DdmTable $extra): void
    {
        $previous = $this->previousNames($extra->history, $table->name, 'Table ' . $table->name);

        if ($previous !== []) {
            $table->renamedFrom(...$previous);
        }

        foreach ($extra->lives as $life) {
            $column = $table->getColumn($life->name) ?? throw $this->error(
                $life->line,
                $life->column,
                sprintf('column %s: table %s has no such column; a dropped column goes in the dropped block.', $life->name, $table->name),
            );
            $previous = $this->previousNames($life->events, $life->name, sprintf('Column %s.%s', $table->name, $life->name));

            if ($previous !== []) {
                $column->renamedFrom(...$previous);
            }
        }

        foreach ($extra->options as [$columnName, $settings, $line, $col]) {
            $column = $table->getColumn($columnName) ?? throw $this->error($line, $col, sprintf('options: table %s has no column %s.', $table->name, $columnName));
            $this->options($column, $settings, $line, $col);
        }

        foreach ($extra->indexes as $index) {
            $this->index($table, $index, true);
        }

        foreach ($extra->platforms as [$platform, $settings, $line, $col]) {
            $platform = strtolower($platform);

            if (! in_array($platform, self::PLATFORMS, true)) {
                throw $this->error($line, $col, sprintf('Unknown platform "%s"; use %s.', $platform, implode(', ', self::PLATFORMS)));
            }

            $options = [];

            foreach ($settings->items as $setting) {
                $options[$setting->name] = $setting->value === null ? true : $this->scalar($setting->value, $setting);
            }

            $table->forPlatform($platform, ...$options);
        }

        foreach ($extra->droppedColumns as [$name, , , $events, $line, $col]) {
            $this->checkDropped($events, $line, $col, 'Column ' . $table->name . '.' . $name);
            $table->droppedColumnInHistory($name, requireEmpty: $this->requiresEmpty($events));
        }
    }

    private function options(Column $column, Settings $settings, int $line, int $col): void
    {
        $batch    = $settings->get('backfill_batch');
        $batch    = $batch?->value !== null ? (int) $batch->value->text : \ErickComp\DeclarativeDatabaseMigrations\Definition\Backfill::DEFAULT_BATCH_SIZE;
        $backfill = $settings->get('backfill');
        $callback = $settings->get('backfill_callback');

        if ($backfill !== null && $callback !== null) {
            throw $this->error($line, $col, sprintf('Column %s: use backfill or backfill_callback, not both.', $column->name));
        }

        $this->wrap($line, $col, function () use ($column, $settings, $batch, $backfill, $callback): void {
            foreach ($settings->items as $setting) {
                match ($setting->name) {
                    'backfill'          => null,
                    'backfill_callback' => null,
                    'backfill_batch'    => null,
                    'deprecated'        => $column->deprecated(),
                    'charset'           => $column->charset($this->requireString($setting)),
                    'collation'         => $column->collation($this->requireString($setting)),
                    'unsigned'          => $column->unsigned(),
                    'fixed'             => $column->fixed(),
                    default             => throw $this->error($setting->line, $setting->column, sprintf(
                        'Unknown option "%s"; use backfill, backfill_callback, backfill_batch, deprecated, charset, collation, unsigned or fixed.',
                        $setting->name,
                    )),
                };
            }

            if ($backfill !== null) {
                $value = $backfill->value ?? throw $this->error($backfill->line, $backfill->column, 'backfill needs a value.');
                $column->backfill($value->type === Token::EXPR ? Sql::raw($value->text) : $this->scalar($value, $backfill), $batch);
            }

            if ($callback !== null) {
                $column->backfill($this->callable($callback, 'backfill_callback'), $batch);
            }
        });
    }

    private function splitTable(TableNode $node, ?DdmTable $extra, ?array $options, Database $database): void
    {
        $settings = $options[1] ?? new Settings();
        $pattern  = $node->name;
        $name     = $this->stringSetting($settings, 'name')
            ?? (trim((string) preg_replace('/\{[^}]*\}.*$/', '', $pattern), '_') ?: $pattern);

        $splitTable = $this->wrap($node->line, $node->column, fn () => $database->splitTable($name, $pattern, function (Table $table) use ($node, $extra): void {
            $this->defineTable($table, $node);

            if ($extra !== null) {
                $this->applyExtra($table, $extra);
            }
        }));

        $this->tables[strtolower($pattern)] = $splitTable->template;
        [$line, $col] = $options === null ? [$node->line, $node->column] : [$options[2], $options[3]];

        $this->wrap($line, $col, function () use ($splitTable, $settings): void {
            foreach ($settings->items as $setting) {
                match ($setting->name) {
                    'name'         => null,
                    'ensure_ahead' => $splitTable->ensureAhead((int) ($setting->value?->text ?? 1)),
                    'evolve'       => $splitTable->evolve($this->evolve($setting)),
                    'freeze'       => $splitTable->freeze(self::list($this->requireString($setting))),
                    'instances'    => $splitTable->instances($this->callable($setting, 'instances')),
                    default        => throw $this->error($setting->line, $setting->column, sprintf(
                        'Unknown split table option "%s"; use name, ensure_ahead, evolve, freeze or instances.',
                        $setting->name,
                    )),
                };
            }
        });
    }

    private function evolve(Setting $setting): Evolve
    {
        $text = strtolower(trim($setting->value?->text ?? ''));

        return match (true) {
            $text === 'current_onward'                              => Evolve::currentOnward(),
            $text === 'all'                                         => Evolve::all(),
            $text === 'none'                                        => Evolve::none(),
            preg_match('/^since\s+(\S+)$/', $text, $match) === 1   => Evolve::since($match[1]),
            default => throw $this->error($setting->line, $setting->column, sprintf(
                'Unknown evolve "%s"; use current_onward, all, none or since <key>.',
                $setting->value?->text,
            )),
        };
    }

    private function droppedTable(TableNode $node, Database $database): void
    {
        $this->checkSchema($node->schema, $node->line, $node->column);
        $this->checkDropped($node->history, $node->line, $node->column, 'Table ' . $node->name);

        foreach ($node->lives as $life) {
            $this->previousNames($life->events, null, sprintf('Column %s.%s', $node->name, $life->name));
        }

        $database->droppedTableInHistory($node->name, requireEmpty: $this->requiresEmpty($node->history));
    }

    /**
     * Names from the "created as" and "renamed to" lines, oldest first, without the current one.
     *
     * @param list<Event> $events
     *
     * @return list<string>
     */
    private function previousNames(array $events, ?string $current, string $label): array
    {
        $names = [];

        foreach ($events as $event) {
            $requireEmpty = $event->settings->get('require_empty');

            if ($requireEmpty !== null && $event->kind !== Event::DROPPED) {
                throw $this->error($requireEmpty->line, $requireEmpty->column, 'require_empty only goes on a "dropped" line.');
            }

            if (($event->kind === Event::CREATED || $event->kind === Event::RENAMED) && $event->name !== null) {
                if ($event->kind === Event::CREATED && $names !== []) {
                    throw $this->error($event->line, $event->column, sprintf('%s: "created as" must come first.', $label));
                }

                $names[] = $event->name;
            }

            if ($event->kind === Event::DROPPED && $current !== null) {
                throw $this->error($event->line, $event->column, sprintf('%s is declared, so it cannot be dropped; move it to a dropped block.', $label));
            }
        }

        if ($names === [] || $current === null) {
            return $names;
        }

        $last = array_pop($names);

        if (strcasecmp($last, $current) !== 0) {
            $event = $events[array_key_last($events)];

            throw $this->error($event->line, $event->column, sprintf('%s: the last name in its history is "%s"; it must be the current name.', $label, $last));
        }

        return array_values(array_filter($names, static fn (string $n): bool => strcasecmp($n, $current) !== 0));
    }

    /** @param list<Event> $events */
    private function checkDropped(array $events, int $line, int $column, string $label): void
    {
        foreach ($events as $i => $event) {
            if ($event->kind === Event::DROPPED && $i !== array_key_last($events)) {
                throw $this->error($event->line, $event->column, sprintf('%s: "dropped" must be the last line of its history.', $label));
            }
        }
    }

    /**
     * Whether the "dropped" line says [require_empty]: the drop happens only while the table has
     * no rows, or the column no value other than NULL.
     *
     * @param list<Event> $events
     */
    private function requiresEmpty(array $events): bool
    {
        $requiresEmpty = false;

        foreach ($events as $event) {
            $setting = $event->settings->get('require_empty');

            if ($setting === null) {
                continue;
            }

            if ($event->kind !== Event::DROPPED) {
                throw $this->error($setting->line, $setting->column, 'require_empty only goes on a "dropped" line.');
            }

            if ($setting->value !== null) {
                throw $this->error($setting->line, $setting->column, 'require_empty takes no value: write [require_empty].');
            }

            $requiresEmpty = true;
        }

        return $requiresEmpty;
    }

    // ------------------------------------------------------------------ helpers

    private function callable(Setting $setting, string $what): Closure
    {
        $name = $this->requireString($setting);

        if (! is_callable($name)) {
            throw $this->error($setting->line, $setting->column, sprintf(
                '%s "%s" is not callable. Use a static method, Class::method, that the autoloader can find.',
                $what,
                $name,
            ));
        }

        return Closure::fromCallable($name);
    }

    private function requireString(Setting $setting): string
    {
        $value = $setting->value;

        if ($value === null || ($value->type !== Token::STRING && $value->type !== Token::QUOTED && $value->type !== Value::WORDS && $value->type !== Token::NUMBER)) {
            throw $this->error($setting->line, $setting->column, sprintf('%s needs a string value.', $setting->name));
        }

        return $value->text;
    }

    private function stringSetting(Settings $settings, string $name): ?string
    {
        $setting = $settings->get($name);

        return $setting === null ? null : $this->requireString($setting);
    }

    /** @return list<string> */
    private static function list(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), explode(',', $text)), static fn (string $s): bool => $s !== ''));
    }

    private function checkSchema(?string $schema, int $line, int $column): void
    {
        if ($schema !== null && strcasecmp($schema, 'public') !== 0) {
            throw $this->error($line, $column, sprintf('Schema "%s" is not supported yet; only public (or no schema).', $schema));
        }
    }

    /**
     * Runs $action and turns definition errors into errors at this place of the file.
     *
     * @template T
     *
     * @param Closure(): T $action
     *
     * @return T
     */
    private function wrap(int $line, int $column, Closure $action): mixed
    {
        try {
            return $action();
        } catch (DbmlException $e) {
            throw $e;
        } catch (DefinitionException $e) {
            throw $this->error($line, $column, $e->getMessage());
        }
    }

    private function error(int $line, int $column, string $message): DbmlException
    {
        return DbmlException::at($this->file, $line, $column, $message);
    }
}
