<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * A Table or TablePartial of the diagram. In an @ddm "dropped Table" it is the last definition,
 * with its history.
 *
 * @internal
 */
final class TableNode
{
    /** @var list<ColumnNode> */
    public array $columns = [];
    /** @var list<IndexNode> */
    public array $indexes = [];
    /** @var list<array{string, int}> partial name, position among the columns */
    public array $partials = [];
    public ?string $note = null;
    /** @var list<Event> "history" of an @ddm dropped table */
    public array $history = [];
    /** @var list<ColumnLife> */
    public array $lives = [];

    public function __construct(
        public readonly ?string $schema,
        public readonly string $name,
        public readonly ?string $alias,
        public readonly Settings $settings,
        public readonly int $line,
        public readonly int $column,
    ) {
    }
}
