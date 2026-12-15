<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use Doctrine\DBAL\Schema\Table as DbalTable;
use ErickComp\DeclarativeDatabaseMigrations\Config\NameMatcher;
use ErickComp\DeclarativeDatabaseMigrations\Dbal\Names;

/**
 * A hash of the introspected structure of the tables the package manages: columns,
 * indexes and foreign keys. Ignored tables and columns are left out, so changes to them
 * do not make a saved plan stale. Data is not part of it.
 *
 * @internal
 */
final class SchemaFingerprint
{
    /** @param iterable<DbalTable> $tables */
    public static function of(iterable $tables, ?NameMatcher $ignore = null): string
    {
        $schema = [];

        foreach ($tables as $table) {
            $name = Names::table($table);

            if ($ignore?->matchesTable($name)) {
                continue;
            }

            $schema[strtolower($name)] = self::table($table, $name, $ignore);
        }

        ksort($schema, SORT_STRING);

        return hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    /** @return array<string, mixed> */
    private static function table(DbalTable $table, string $name, ?NameMatcher $ignore): array
    {
        $columns = [];

        foreach ($table->getColumns() as $column) {
            $columnName = Names::column($column);

            if ($ignore?->matchesColumn($name, $columnName)) {
                continue;
            }

            $default = $column->getDefault();

            $columns[] = [
                strtolower($columnName),
                $column->getTypeName(),
                $column->getLength(),
                $column->getPrecision(),
                $column->getScale(),
                $column->getUnsigned(),
                $column->getFixed(),
                $column->getNotnull(),
                is_scalar($default) || $default === null ? $default : get_debug_type($default),
                $column->getAutoincrement(),
                $column->getComment(),
                $column->getCharset(),
                $column->getCollation(),
            ];
        }

        $indexes = [];

        foreach ($table->getIndexes() as $index) {
            $indexes[strtolower(Names::index($index))] = [
                array_map(strtolower(...), Names::indexColumns($index)),
                $index->getType()->name,
                $index->isPrimary(),
            ];
        }

        ksort($indexes, SORT_STRING);

        $foreignKeys = [];

        foreach ($table->getForeignKeys() as $foreignKey) {
            $foreignKeys[] = [
                strtolower(Names::foreignKey($foreignKey)),
                array_map(strtolower(...), Names::foreignKeyColumns($foreignKey)),
                strtolower($foreignKey->getReferencedTableName()->getUnqualifiedName()->getValue()),
                array_map(
                    static fn ($n): string => strtolower($n->getIdentifier()->getValue()),
                    $foreignKey->getReferencedColumnNames(),
                ),
                $foreignKey->getOnDeleteAction()->value,
                $foreignKey->getOnUpdateAction()->value,
            ];
        }

        sort($foreignKeys);

        return [
            'columns'      => $columns,
            'primary_key'  => array_map(strtolower(...), Names::primaryKeyColumns($table)),
            'indexes'      => $indexes,
            'foreign_keys' => $foreignKeys,
        ];
    }
}
