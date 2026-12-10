<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * A relationship. Inline refs (column setting "ref: > users.id") have no left endpoint:
 * the column carrying the setting is the left side.
 *
 * @internal
 */
final readonly class Ref
{
    public function __construct(
        public ?string $name,
        public ?Endpoint $left,
        public string $operator,
        public Endpoint $right,
        public Settings $settings,
        public int $line,
        public int $column,
    ) {
    }
}
