<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Generation;

use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;

/**
 * The statements that declare one table (or a split table template), as written by {@see TableWriter}.
 *
 * @internal
 */
final readonly class TableCode
{
    /**
     * @param list<Statement> $statements
     * @param list<string>    $notes      things the generator could not express exactly
     */
    public function __construct(
        public array $statements,
        public array $notes = [],
    ) {
    }

    /** The body of the table closure, one statement per line. */
    public function render(string $indent): string
    {
        return implode("\n", array_map(
            static fn (Statement $s): string => $indent . $s->render('$t'),
            $this->statements,
        ));
    }

    public function applyTo(Table $table): void
    {
        foreach ($this->statements as $statement) {
            $statement->apply($table);
        }
    }

    /** Compares structure only, so that two split table instances can be told apart. */
    public function sameAs(self $other): bool
    {
        return $this->render('') === $other->render('');
    }

    /** @return list<string> lower-cased names of the declared columns */
    public function columnNames(): array
    {
        $table = new Table('ddm_shape');
        $this->applyTo($table);

        return array_map(static fn ($c): string => strtolower($c->name), $table->columns());
    }
}
