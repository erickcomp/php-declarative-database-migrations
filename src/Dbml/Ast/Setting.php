<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

/**
 * One item between brackets: "pk", "not null", "default: 10", "ref: > users.id".
 *
 * @internal
 */
final readonly class Setting
{
    /** @param string $name lower-cased, words separated by one space */
    public function __construct(
        public string $name,
        public ?Value $value,
        public int $line,
        public int $column,
        public ?Ref $ref = null,
    ) {
    }
}
