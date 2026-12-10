<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * "Table <name> { ... }" in an @ddm block: what the diagram cannot say about a table.
 *
 * @internal
 */
final class DdmTable
{
    /** @var list<Event> */
    public array $history = [];
    /** @var list<ColumnLife> */
    public array $lives = [];
    /** @var list<array{string, Settings, int, int}> column, settings, line, column */
    public array $options = [];
    /** @var list<IndexNode> */
    public array $indexes = [];
    /** @var list<array{string, Settings, int, int}> platform, settings, line, column */
    public array $platforms = [];
    /** @var list<array{string, ?TypeRef, Settings, list<Event>, int, int}> name, type, settings, life, line, column */
    public array $droppedColumns = [];

    public function __construct(
        public readonly string $name,
        public readonly Settings $settings,
        public readonly int $line,
        public readonly int $column,
    ) {
    }
}
