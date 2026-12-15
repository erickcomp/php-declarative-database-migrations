<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Schema\Column as DbalColumn;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Table as DbalTable;
use Doctrine\DBAL\Types\Type;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\Names;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\TableBuilder;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Naming\IdentifierNamer;
use Throwable;

/**
 * Turns an introspected table into definition statements ($t->id(), $t->string('email', 190)...).
 *
 * Every column is written with the shortest form that the platform declares exactly like the
 * live column: shortcuts first (id(), string(), timestamps()...), the explicit
 * column($name, $type) form with every attribute last. Index and foreign key names are left
 * out when they follow the naming convention, so that the definition stays portable.
 *
 * @internal
 */
final readonly class TableWriter
{
    private TableBuilder $builder;

    public function __construct(
        private AbstractPlatform $platform,
        private IdentifierNamer $namer,
        /** Collation that columns get when they do not set one (SQL Server: the database collation). */
        private ?string $defaultCollation = null,
        /** Whether the definitions read columns as nullable unless they say notNull(). */
        private bool $nullableByDefault = true,
    ) {
        $this->builder = new TableBuilder($platform, $namer);
    }

    /**
     * @param bool         $template     write a split table template: explicit names that contain the table
     *                                   name use "{table}" instead
     * @param list<string> $skipColumns  lower-cased names of columns left out (ignored by the configuration)
     */
    public function write(DbalTable $table, bool $template = false, array $skipColumns = []): TableCode
    {
        $name       = Names::table($table);
        $skip       = array_flip($skipColumns);
        $primaryKey = Names::primaryKeyColumns($table);
        $solePk     = count($primaryKey) === 1 ? strtolower($primaryKey[0]) : null;
        $notes      = [];
        /** @var list<list<array{string, array<int|string, mixed>}>> $rows */
        $rows = [];
        /** @var array<string, int> $rowOf lower-cased column name => row */
        $rowOf  = [];
        $pkDone = false;
        /** @var array<int, string> $comments row => comment */
        $comments = [];

        [$tableCharset, $tableCollation] = $this->tableCharsetAndCollation($table);

        $columns = array_values(array_filter(
            $table->getColumns(),
            static fn (DbalColumn $c): bool => ! isset($skip[strtolower(Names::column($c))]),
        ));

        for ($i = 0, $count = count($columns); $i < $count; $i++) {
            $column = $columns[$i];
            $key    = strtolower(Names::column($column));
            $next   = $columns[$i + 1] ?? null;

            if (
                $key === 'created_at'
                && $next !== null
                && strtolower(Names::column($next)) === 'updated_at'
                && $this->sameColumn($column, [['dateTime', ['created_at']], ['nullable', []]], $tableCharset, $tableCollation)
                && $this->sameColumn($next, [['dateTime', ['updated_at']], ['nullable', []]], $tableCharset, $tableCollation)
                && Names::column($column) === 'created_at'
                && Names::column($next) === 'updated_at'
            ) {
                $rows[] = [['timestamps', []]];
                $i++;

                continue;
            }

            if (Names::column($column) === 'deleted_at' && $this->sameColumn($column, [['softDeletes', []]], $tableCharset, $tableCollation)) {
                $rowOf[$key] = count($rows);
                $rows[]      = [['softDeletes', []]];

                continue;
            }

            [$calls, $consumesPk, $exact] = $this->column($column, $key === $solePk, $tableCharset, $tableCollation);

            if ($consumesPk) {
                $pkDone = true;
            }

            if (! $exact) {
                $notes[] = sprintf('Column %s.%s has no exact equivalent; review it.', $name, Names::column($column));
            }

            if (is_string($column->getDefault()) && str_starts_with(strtolower($column->getDefault()), 'nextval(')) {
                $notes[] = sprintf(
                    'Column %s.%s is a serial column (its default reads a sequence). It is kept as it is, so the plan stays empty; id() or increments() would make it an identity column.',
                    $name,
                    Names::column($column),
                );
            }

            $rowOf[$key] = count($rows);
            $rows[]      = $calls;
        }

        if ($primaryKey !== [] && ! $pkDone) {
            $rows[] = [['primary', [count($primaryKey) === 1 ? $primaryKey[0] : $primaryKey]]];
        }

        $foreignKeyNames = [];

        foreach ($table->getForeignKeys() as $foreignKey) {
            $foreignKeyNames[strtolower(Names::foreignKey($foreignKey))] = array_map(strtolower(...), Names::foreignKeyColumns($foreignKey));
        }

        foreach ($table->getIndexes() as $index) {
            if ($index->isPrimary()) {
                continue;
            }

            $columnsOf = Names::indexColumns($index);
            $lower     = array_map(strtolower(...), $columnsOf);
            $indexName = Names::index($index);

            if (array_intersect($lower, $skipColumns) !== []) {
                continue;
            }

            // MySQL creates an index for each foreign key; the definition recreates it on its own.
            if (($foreignKeyNames[strtolower($indexName)] ?? null) === $lower) {
                continue;
            }

            [$method, $suffix] = match ($index->getType()) {
                IndexType::UNIQUE   => ['unique', 'unique'],
                IndexType::FULLTEXT => ['fullText', 'fulltext'],
                default             => ['index', 'index'],
            };

            if ($index->getPredicate() !== null || $index->getIndexedColumns() !== [] && array_filter(
                $index->getIndexedColumns(),
                static fn ($c): bool => $c->getLength() !== null,
            ) !== []) {
                $notes[] = sprintf('Index %s on %s has a predicate or column lengths, which definitions cannot express; it is declared without them.', $indexName, $name);
            }

            $explicit = $this->namer->index($name, $columnsOf, $suffix) === strtolower($indexName)
                ? null
                : $this->explicitName($indexName, $name, $template);

            if ($explicit === null && count($columnsOf) === 1 && $method !== 'fullText' && isset($rowOf[$lower[0]])) {
                $rows[$rowOf[$lower[0]]][] = [$method, []];

                continue;
            }

            $arguments = [count($columnsOf) === 1 ? $columnsOf[0] : $columnsOf];

            if ($explicit !== null) {
                $arguments[] = $explicit;
            }

            $rows[] = [[$method, $arguments]];

            // DBAL reports an index for a foreign key that has none (SQLite); declaring it keeps the plan empty.
            if (self::isImplicit($indexName, $lower, $foreignKeyNames)) {
                $comments[count($rows) - 1] = 'index DBAL assumes for the foreign key; the database has none';
            }
        }

        foreach ($table->getForeignKeys() as $foreignKey) {
            $columnsOf  = Names::foreignKeyColumns($foreignKey);
            $lower      = array_map(strtolower(...), $columnsOf);
            $referenced = $foreignKey->getReferencedTableName()->getUnqualifiedName()->getValue();
            $refColumns = array_values(array_map(
                static fn (UnqualifiedName $n): string => $n->getIdentifier()->getValue(),
                $foreignKey->getReferencedColumnNames(),
            ));
            $keyName    = Names::foreignKey($foreignKey);
            $actions    = self::actions($foreignKey->getOnDeleteAction(), $foreignKey->getOnUpdateAction());

            if (array_intersect($lower, $skipColumns) !== []) {
                continue;
            }

            $conventional = $keyName === '' || $this->namer->index($name, $columnsOf, 'foreign') === strtolower($keyName);

            if ($conventional && count($columnsOf) === 1 && $refColumns === ['id'] && isset($rowOf[$lower[0]]) && ! self::endsWithKey($rows[$rowOf[$lower[0]]])) {
                $row = $rows[$rowOf[$lower[0]]];

                if ($row[0][0] === 'unsignedBigInteger') {
                    $row[0][0] = 'foreignId';
                }

                $row[]                      = ['constrained', self::guessesTable($columnsOf[0], $referenced) ? [] : [$referenced]];
                $rows[$rowOf[$lower[0]]] = [...$row, ...$actions];

                continue;
            }

            $arguments = [count($columnsOf) === 1 ? $columnsOf[0] : $columnsOf];

            if (! $conventional) {
                $arguments[] = $this->explicitName($keyName, $name, $template);
            }

            $row = [['foreign', $arguments]];

            if ($refColumns !== ['id']) {
                $row[] = ['references', [count($refColumns) === 1 ? $refColumns[0] : $refColumns]];
            }

            $row[]  = ['on', [$referenced]];
            $rows[] = [...$row, ...$actions];
        }

        $comment = $table->getComment();

        if ($comment !== null && $comment !== '') {
            $rows[] = [['comment', [$comment]]];
        }

        if ($this->platform instanceof AbstractMySQLPlatform) {
            $options = array_filter([
                'engine'    => $table->getOption('engine'),
                'charset'   => $tableCharset,
                'collation' => $tableCollation,
            ], static fn (mixed $v): bool => is_string($v) && $v !== '');

            if ($options !== []) {
                $rows[] = [['forPlatform', ['mysql', ...$options]]];
            }
        }

        $statements = [];

        foreach ($rows as $i => $calls) {
            $statements[] = new Statement($calls, $comments[$i] ?? null);
        }

        return new TableCode($statements, $notes);
    }

    /**
     * @return array{list<array{string, array<int|string, mixed>}>, bool, bool} calls, whether they declare
     *                                                                         the primary key, whether exact
     */
    private function column(DbalColumn $column, bool $solePk, ?string $tableCharset, ?string $tableCollation): array
    {
        $name     = Names::column($column);
        $type     = Type::getTypeRegistry()->lookupName($column->getType());
        $length   = $column->getLength();
        $unsigned = $column->getUnsigned();
        $autoInc  = $column->getAutoincrement();

        /** @var list<array{list<array{string, array<int|string, mixed>}>, bool}> $bases */
        $bases = [];

        if ($autoInc && $solePk && in_array($type, ['bigint', 'integer'], true)) {
            $bases[] = [[['id', $name === 'id' ? [] : [$name]]], true];
            $bases[] = [[['increments', [$name]]], true];
        }

        foreach ($this->shortcuts($name, $type, $length, $column->getPrecision(), $column->getScale(), $unsigned, $column->getFixed()) as $calls) {
            if ($autoInc) {
                $calls[] = ['autoIncrement', []];
            }

            $bases[] = [$calls, false];
        }

        $explicit = [['column', [$name, $type]]];

        if ($length !== null) {
            $explicit[] = ['length', [$length]];
        }

        if ($column->getPrecision() !== null) {
            $explicit[] = ['precision', [$column->getPrecision(), $column->getScale()]];
        }

        if ($unsigned) {
            $explicit[] = ['unsigned', []];
        }

        if ($column->getFixed()) {
            $explicit[] = ['fixed', []];
        }

        if ($autoInc) {
            $explicit[] = ['autoIncrement', []];
        }

        $bases[] = [$explicit, false];

        // Shortest first: id() is already NOT NULL, so notNull() is only added when needed.
        $modifierSets = match (true) {
            $this->nullableByDefault && $column->getNotnull()     => [[], [['notNull', []]]],
            $this->nullableByDefault                              => [[]],
            $column->getNotnull()                                 => [[]],
            default                                               => [[['nullable', []]]],
        };
        $modifiers = $modifierSets[array_key_last($modifierSets)];

        $defaults = $this->defaults($column, $type);
        $after    = [];

        if ($column->getComment() !== '') {
            $after[] = ['comment', [$column->getComment()]];
        }

        if ($column->getValues() !== []) {
            $after[] = ['values', [$column->getValues()]];
        }

        $charset   = $column->getCharset();
        $collation = $column->getCollation();

        if ($collation !== null && strcasecmp($collation, (string) ($tableCollation ?? $this->defaultCollation)) !== 0) {
            if ($charset !== null && $this->platform instanceof AbstractMySQLPlatform && strcasecmp($charset, (string) $tableCharset) !== 0) {
                $after[] = ['charset', [$charset]];
            }

            $after[] = ['collation', [$collation]];
        }

        foreach ($bases as [$base, $consumesPk]) {
            foreach ($modifierSets as $modifierSet) {
                foreach ($defaults as $default) {
                    $calls = [...$base, ...$modifierSet, ...$default, ...$after];

                    if ($this->sameColumn($column, $calls, $tableCharset, $tableCollation)) {
                        return [$calls, $consumesPk, true];
                    }
                }
            }
        }

        return [[...$explicit, ...$modifiers, ...$defaults[0], ...$after], false, false];
    }

    /**
     * Shortcut forms for a DBAL type, most natural first.
     *
     * @return list<list<array{string, array<int|string, mixed>}>>
     */
    private function shortcuts(string $name, string $type, ?int $length, ?int $precision, int $scale, bool $unsigned, bool $fixed): array
    {
        $unsignedCall = $unsigned ? [['unsigned', []]] : [];
        $withLength   = static fn (array $calls): array => $length === null ? [$calls] : [$calls, [...$calls, ['length', [$length]]]];

        return match ($type) {
            'string' => $length === null ? [] : [[$fixed
                ? ['char', $length === 255 ? [$name] : [$name, $length]]
                : ['string', $length === 255 ? [$name] : [$name, $length]]]],
            'text'     => $withLength([['text', [$name]]]),
            'integer'  => [$unsigned ? [['unsignedInteger', [$name]]] : [['integer', [$name]]]],
            'bigint'   => [$unsigned ? [['unsignedBigInteger', [$name]]] : [['bigInteger', [$name]]]],
            'smallint' => [[['smallInteger', [$name]], ...$unsignedCall]],
            'boolean'  => [[['boolean', [$name]]]],
            'decimal'  => $precision === null ? [] : [[
                ['decimal', $precision === 8 && $scale === 2 ? [$name] : [$name, $precision, $scale]],
                ...$unsignedCall,
            ]],
            'float'                                  => [[['float', [$name]], ...$unsignedCall]],
            'date', 'date_immutable'                 => [[['date', [$name]]]],
            'time', 'time_immutable'                 => [[['time', [$name]]]],
            'datetime', 'datetime_immutable'         => [[['dateTime', [$name]]]],
            'datetimetz', 'datetimetz_immutable'     => [[['dateTimeTz', [$name]]]],
            'json'                                   => [[['json', [$name]]]],
            'guid'                                   => [[['uuid', [$name]]]],
            'blob'                                   => $withLength([['binary', [$name]]]),
            'binary'                                 => $length === null ? [] : [[['binary', [$name, $length]], ...($fixed ? [['fixed', []]] : [])]],
            default                                  => [],
        };
    }

    /**
     * Ways to write the column default, most natural first.
     *
     * @return non-empty-list<list<array{string, array<int|string, mixed>}>>
     */
    private function defaults(DbalColumn $column, string $type): array
    {
        $default = $column->getDefault();

        if ($default === null) {
            return [[]];
        }

        if ($default instanceof CurrentTimestamp) {
            return [[['useCurrent', []]]];
        }

        if (! is_scalar($default)) {
            return [[]];
        }

        $variants = [];

        if ($type === 'boolean' && is_string($default)) {
            $lower = strtolower($default);

            if (in_array($lower, ['1', 'true', 't', "b'1'"], true)) {
                $variants[] = [['default', [true]]];
            } elseif (in_array($lower, ['0', 'false', 'f', "b'0'"], true)) {
                $variants[] = [['default', [false]]];
            }
        }

        if (in_array($type, ['integer', 'bigint', 'smallint'], true) && is_string($default) && preg_match('/^-?\d+$/', $default) === 1) {
            $variants[] = [['default', [(int) $default]]];
        }

        $variants[] = [['default', [$default]]];

        return $variants;
    }

    /**
     * Whether the calls, applied to a scratch table, give a column that the platform declares
     * exactly like $actual. Charset and collation are compared against the table defaults, the way
     * the MySQL comparator does.
     *
     * @param list<array{string, array<int|string, mixed>}> $calls
     */
    private function sameColumn(DbalColumn $actual, array $calls, ?string $tableCharset, ?string $tableCollation): bool
    {
        $scratch = new Table('ddm_scratch', $this->nullableByDefault);

        try {
            (new Statement($calls))->apply($scratch);
        } catch (Throwable) {
            return false;
        }

        $declared = $scratch->getColumn(Names::column($actual));

        if ($declared === null) {
            return false;
        }

        $built = $this->builder->column($declared);

        return $this->platform->columnsEqual(
            $this->normalize($actual, $tableCharset, $tableCollation),
            $this->normalize($built, $tableCharset, $tableCollation),
        );
    }

    private function normalize(DbalColumn $column, ?string $tableCharset, ?string $tableCollation): DbalColumn
    {
        $editor    = $column->edit();
        $collation = $column->getCollation();

        if ($collation === null || strcasecmp($collation, (string) ($tableCollation ?? $this->defaultCollation)) === 0) {
            $editor->setCollation(null);
        }

        $charset = $column->getCharset();

        if ($charset === null || $collation === null || strcasecmp($charset, (string) $tableCharset) === 0) {
            $editor->setCharset(null);
        }

        return $editor->create();
    }

    /** @return array{?string, ?string} */
    private function tableCharsetAndCollation(DbalTable $table): array
    {
        if (! $this->platform instanceof AbstractMySQLPlatform) {
            return [null, null];
        }

        $charset   = $table->getOption('charset');
        $collation = $table->getOption('collation');

        if (! is_string($charset) && is_string($collation) && str_contains($collation, '_')) {
            $charset = explode('_', $collation, 2)[0];
        }

        return [is_string($charset) ? $charset : null, is_string($collation) ? $collation : null];
    }

    private function explicitName(string $objectName, string $tableName, bool $template): string
    {
        if (! $template) {
            return $objectName;
        }

        $position = stripos($objectName, $tableName);

        return $position === false
            ? $objectName
            : substr($objectName, 0, $position) . '{table}' . substr($objectName, $position + strlen($tableName));
    }

    /**
     * @param list<string>                $columns
     * @param array<string, list<string>> $foreignKeys
     */
    private static function isImplicit(string $indexName, array $columns, array $foreignKeys): bool
    {
        return preg_match('/^IDX_[0-9A-F]{16}$/', $indexName) === 1 && in_array($columns, $foreignKeys, true);
    }

    /** @return list<array{string, array<int|string, mixed>}> */
    private static function actions(ReferentialAction $onDelete, ReferentialAction $onUpdate): array
    {
        $calls = match ($onDelete) {
            ReferentialAction::CASCADE     => [['cascadeOnDelete', []]],
            ReferentialAction::SET_NULL    => [['nullOnDelete', []]],
            ReferentialAction::RESTRICT    => [['restrictOnDelete', []]],
            ReferentialAction::SET_DEFAULT => [['onDelete', ['set default']]],
            default                        => [],
        };

        if ($onUpdate !== ReferentialAction::NO_ACTION) {
            $calls[] = ['onUpdate', [strtolower($onUpdate->value)]];
        }

        return $calls;
    }

    /** @param list<array{string, array<int|string, mixed>}> $calls */
    private static function endsWithKey(array $calls): bool
    {
        foreach ($calls as [$method]) {
            if ($method === 'constrained') {
                return true;
            }
        }

        return false;
    }

    private static function guessesTable(string $column, string $referenced): bool
    {
        $scratch = new Table('ddm_scratch');

        try {
            $foreignKey = $scratch->foreignId($column)->constrained();
        } catch (Throwable) {
            return false;
        }

        return $foreignKey->referencedTable === $referenced;
    }
}
