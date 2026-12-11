<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml\Ast;

use ErickComp\DeclarativeDatabaseMigrations\Dbml\Token;

/**
 * A setting value: a string, number, expression, color, quoted name, or bare words
 * (cascade, no action, true, null).
 *
 * @internal
 */
final readonly class Value
{
    public const string WORDS = 'words';

    public function __construct(
        public string $type,
        public string $text,
    ) {
    }

    public function isWords(?string $words = null): bool
    {
        return $this->type === self::WORDS && ($words === null || strcasecmp($this->text, $words) === 0);
    }

    public function isString(): bool
    {
        return $this->type === Token::STRING || $this->type === Token::QUOTED;
    }
}
