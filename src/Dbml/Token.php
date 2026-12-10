<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Dbml;

/** @internal */
final readonly class Token
{
    public const string IDENT  = 'identifier';
    public const string STRING = 'string';
    public const string QUOTED = 'quoted name';
    public const string NUMBER = 'number';
    public const string EXPR   = 'expression';
    public const string COLOR  = 'color';
    public const string SYMBOL = 'symbol';
    public const string DDM    = '@ddm block';
    public const string EOF    = 'end of file';

    public function __construct(
        public string $type,
        public string $value,
        public int $line,
        public int $column,
    ) {
    }

    public function is(string $type, ?string $value = null): bool
    {
        return $this->type === $type && ($value === null || $this->value === $value);
    }

    public function isSymbol(string $symbol): bool
    {
        return $this->type === self::SYMBOL && $this->value === $symbol;
    }

    /** An identifier with this text, case ignored. */
    public function isWord(string $word): bool
    {
        return $this->type === self::IDENT && strcasecmp($this->value, $word) === 0;
    }

    /** An identifier or a double-quoted name. */
    public function isName(): bool
    {
        return $this->type === self::IDENT || $this->type === self::QUOTED;
    }

    public function describe(): string
    {
        return match ($this->type) {
            self::EOF    => 'the end of the file',
            self::DDM    => 'an @ddm block',
            self::STRING => sprintf("'%s'", $this->value),
            self::QUOTED => sprintf('"%s"', $this->value),
            self::EXPR   => sprintf('`%s`', $this->value),
            default      => sprintf('"%s"', $this->value),
        };
    }
}
