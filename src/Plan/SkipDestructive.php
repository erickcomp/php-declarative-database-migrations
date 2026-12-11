<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

/**
 * Destructive steps to leave out of an apply: they stay pending, and the next plan shows them
 * again. Names are explicit: a table ("orders") for a table drop, "table.column" for a column
 * drop or a narrowing type change. A name that matches no destructive step is an error, so
 * that a typo does not go unnoticed.
 */
final readonly class SkipDestructive
{
    /** @var list<string> lower-cased */
    public array $names;

    /** @param list<string> $names */
    private function __construct(public bool $all, array $names)
    {
        $this->names = array_values(array_unique(array_map(
            static fn (string $name): string => strtolower(trim($name)),
            array_filter($names, static fn (string $name): bool => trim($name) !== ''),
        )));
    }

    public static function none(): self
    {
        return new self(false, []);
    }

    public static function all(): self
    {
        return new self(true, []);
    }

    /** @param list<string> $names tables, or table.column */
    public static function only(array $names): self
    {
        return new self(false, $names);
    }

    /** From a comma-separated list, as given on the command line. */
    public static function fromList(string $list): self
    {
        return self::only(explode(',', $list));
    }

    public function isNone(): bool
    {
        return ! $this->all && $this->names === [];
    }

    /** @param string $object a table name, or table.column */
    public function skips(string $object): bool
    {
        return $this->all || in_array(strtolower($object), $this->names, true);
    }
}
