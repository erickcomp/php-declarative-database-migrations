<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbal;

use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Platforms\SQLServerPlatform;
use Doctrine\DBAL\Schema\Column as DbalColumn;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\ForeignKeyConstraint\ReferentialAction;
use Doctrine\DBAL\Schema\Index as DbalIndex;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table as DbalTable;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Column;
use ErickComp\DeclarativeDatabaseMigrations\Definition\IndexKind;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Naming\IdentifierNamer;

/**
 * Turns a declared {@see Table} into Doctrine DBAL objects for one platform.
 *
 * @internal
 */
final readonly class TableBuilder
{
    public function __construct(
        private AbstractPlatform $platform,
        private IdentifierNamer $namer = new IdentifierNamer(),
    ) {
    }

    public static function platformFamily(AbstractPlatform $platform): string
    {
        return match (true) {
            $platform instanceof AbstractMySQLPlatform => 'mysql',
            $platform instanceof PostgreSQLPlatform    => 'postgresql',
            $platform instanceof SQLitePlatform        => 'sqlite',
            $platform instanceof SQLServerPlatform     => 'sqlserver',
            default                                    => 'other',
        };
    }

    /**
     * @param string                      $name           table name to build (differs from the definition for split table instances)
     * @param array<string, DbalColumn>   $columnOverrides lower-cased name => column to use instead of the declared one
     * @param list<DbalColumn>            $extraColumns    columns kept from the database (undeclared, not dropped)
     * @param list<DbalIndex>             $extraIndexes
     * @param list<ForeignKeyConstraint>  $extraForeignKeys
     * @param list<string>                $excludeColumns  lower-cased names of declared columns left out
     *                                                     (deprecated columns that no longer exist)
     */
    public function build(
        Table $definition,
        string $name,
        array $columnOverrides = [],
        array $extraColumns = [],
        array $extraIndexes = [],
        array $extraForeignKeys = [],
        array $excludeColumns = [],
    ): DbalTable {
        $columns  = [];
        $excluded = array_flip($excludeColumns);

        foreach ($definition->columns() as $column) {
            if (isset($excluded[strtolower($column->name)])) {
                continue;
            }

            $columns[] = $columnOverrides[strtolower($column->name)] ?? $this->column($column);
        }

        array_push($columns, ...$extraColumns);

        $foreignKeys = $this->foreignKeys($definition, $name);

        $editor = DbalTable::editor()
            ->setUnquotedName($name)
            ->setColumns(...$columns)
            ->setIndexes(...[...$this->indexes($definition, $name, $foreignKeys), ...$extraIndexes])
            ->setForeignKeyConstraints(...[...$foreignKeys, ...$extraForeignKeys])
            ->setOptions($definition->platformOptions[self::platformFamily($this->platform)] ?? []);

        if ($definition->primaryKey !== null) {
            $editor->setPrimaryKeyConstraint(
                PrimaryKeyConstraint::editor()->setUnquotedColumnNames(...$definition->primaryKey)->create(),
            );
        }

        if ($definition->comment !== null) {
            $editor->setComment($definition->comment);
        }

        return $editor->create();
    }

    /** The declared column in its final state. */
    public function column(Column $column): DbalColumn
    {
        $editor = DbalColumn::editor()
            ->setUnquotedName($column->name)
            ->setTypeName($column->type)
            ->setNotNull($column->isNotNull())
            ->setAutoincrement($column->autoIncrement);

        if ($column->length !== null) {
            $editor->setLength($column->length);
        }

        if ($column->precision !== null) {
            $editor->setPrecision($column->precision)->setScale($column->scale ?? 0);
        }

        if ($column->unsigned) {
            $editor->setUnsigned(true);
        }

        if ($column->fixed) {
            $editor->setFixed(true);
        }

        if ($column->defaultIsCurrentTimestamp) {
            $editor->setDefaultValue(new CurrentTimestamp());
        } elseif ($column->hasDefault) {
            $editor->setDefaultValue($column->default);
        }

        if ($column->comment !== null) {
            $editor->setComment($column->comment);
        }

        if ($column->charset !== null) {
            $editor->setCharset($column->charset);
        }

        if ($column->collation !== null) {
            $editor->setCollation($column->collation);
        }

        if ($column->values !== []) {
            $editor->setValues($column->values);
        }

        return $editor->create();
    }

    /**
     * Declared indexes, plus one index per foreign key whose columns no declared index starts
     * with. The extra index is named after the foreign key, which is what MySQL and MariaDB
     * create on their own, so databases built by Laravel migrations compare equal.
     *
     * @param list<ForeignKeyConstraint> $foreignKeys
     *
     * @return list<DbalIndex>
     */
    private function indexes(Table $definition, string $tableName, array $foreignKeys): array
    {
        $indexes = [];

        foreach ($definition->indexes as $index) {
            $suffix = match ($index->kind) {
                IndexKind::Unique   => 'unique',
                IndexKind::Fulltext => 'fulltext',
                IndexKind::Index    => 'index',
            };

            $name = $index->name !== null
                ? $this->namer->explicit($index->name, $tableName)
                : $this->namer->index($tableName, $index->columns, $suffix);

            $indexes[] = DbalIndex::editor()
                ->setUnquotedName($name)
                ->setUnquotedColumnNames(...$index->columns)
                ->setType(match ($index->kind) {
                    IndexKind::Unique   => IndexType::UNIQUE,
                    IndexKind::Fulltext => IndexType::FULLTEXT,
                    IndexKind::Index    => IndexType::REGULAR,
                })
                ->create();
        }

        foreach ($foreignKeys as $foreignKey) {
            $columns = Names::foreignKeyColumns($foreignKey);

            if ($this->isIndexed($columns, $indexes, $definition->primaryKey)) {
                continue;
            }

            $indexes[] = DbalIndex::editor()
                ->setUnquotedName(Names::foreignKey($foreignKey))
                ->setUnquotedColumnNames(...$columns)
                ->create();
        }

        return $indexes;
    }

    /**
     * @param list<string>      $columns
     * @param list<DbalIndex>   $indexes
     * @param list<string>|null $primaryKey
     */
    private function isIndexed(array $columns, array $indexes, ?array $primaryKey): bool
    {
        $columns = array_map(strtolower(...), $columns);
        $starts  = static fn (array $indexed): bool => array_slice(array_map(strtolower(...), $indexed), 0, count($columns)) === $columns;

        if ($primaryKey !== null && $starts($primaryKey)) {
            return true;
        }

        foreach ($indexes as $index) {
            if ($starts(Names::indexColumns($index))) {
                return true;
            }
        }

        return false;
    }

    /** @return list<ForeignKeyConstraint> */
    private function foreignKeys(Table $definition, string $tableName): array
    {
        $foreignKeys = [];

        foreach ($definition->foreignKeys as $foreignKey) {
            $name = $foreignKey->name !== null
                ? $this->namer->explicit($foreignKey->name, $tableName)
                : $this->namer->index($tableName, $foreignKey->columns, 'foreign');

            $foreignKeys[] = ForeignKeyConstraint::editor()
                ->setUnquotedName($name)
                ->setUnquotedReferencingColumnNames(...$foreignKey->columns)
                ->setUnquotedReferencedTableName((string) $foreignKey->referencedTable)
                ->setUnquotedReferencedColumnNames(...$foreignKey->referencedColumns)
                ->setOnDeleteAction(ReferentialAction::from($foreignKey->onDelete))
                ->setOnUpdateAction(ReferentialAction::from($foreignKey->onUpdate))
                ->create();
        }

        return $foreignKeys;
    }
}
