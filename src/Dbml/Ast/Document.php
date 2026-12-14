<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * A parsed DBML file: the diagram, and what its @ddm blocks add.
 *
 * @internal
 */
final class Document
{
    /** @var list<TableNode> */
    public array $tables = [];
    /** @var array<string, TableNode> lower-cased name => partial */
    public array $partials = [];
    /** @var list<Ref> */
    public array $refs = [];
    /** @var list<EnumNode> */
    public array $enums = [];
    /** @var list<DdmTable> */
    public array $ddmTables = [];
    /** @var list<array{string, Settings, int, int}> split table pattern, settings, line, column */
    public array $splitTables = [];
    /** @var list<TableNode> */
    public array $droppedTables = [];
}
