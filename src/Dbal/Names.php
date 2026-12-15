<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbal;

use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ForeignKeyConstraint;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexedColumn;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\Table;

/**
 * Plain-string names of DBAL objects, through the non-deprecated DBAL 4.x accessors.
 * Kept in one place so that DBAL 5 changes touch one file.
 *
 * @internal
 */
final class Names
{
    public static function table(Table $table): string
    {
        return $table->getObjectName()->getUnqualifiedName()->getValue();
    }

    public static function column(Column $column): string
    {
        return $column->getObjectName()->getIdentifier()->getValue();
    }

    public static function index(Index $index): string
    {
        return $index->getObjectName()->getIdentifier()->getValue();
    }

    /** @return list<string> */
    public static function indexColumns(Index $index): array
    {
        return array_values(array_map(
            static fn (IndexedColumn $c): string => $c->getColumnName()->getIdentifier()->getValue(),
            $index->getIndexedColumns(),
        ));
    }

    public static function foreignKey(ForeignKeyConstraint $foreignKey): string
    {
        return $foreignKey->getObjectName()?->getIdentifier()->getValue() ?? '';
    }

    /** @return list<string> */
    public static function foreignKeyColumns(ForeignKeyConstraint $foreignKey): array
    {
        return array_values(array_map(
            static fn (UnqualifiedName $n): string => $n->getIdentifier()->getValue(),
            $foreignKey->getReferencingColumnNames(),
        ));
    }

    /** @return list<string> */
    public static function primaryKeyColumns(Table $table): array
    {
        $primaryKey = $table->getPrimaryKeyConstraint();

        if ($primaryKey === null) {
            return [];
        }

        return array_values(array_map(
            static fn (UnqualifiedName $n): string => $n->getIdentifier()->getValue(),
            $primaryKey->getColumnNames(),
        ));
    }

    /** Whether the index is the one backing the primary key. */
    public static function isPrimaryIndex(Table $table, Index $index): bool
    {
        return $index->isPrimary();
    }

    /** @return array<string, Column> keyed by lower-cased name */
    public static function columnsByName(Table $table): array
    {
        $columns = [];

        foreach ($table->getColumns() as $column) {
            $columns[strtolower(self::column($column))] = $column;
        }

        return $columns;
    }
}
