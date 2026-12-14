<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\SplitTables;

/**
 * One table of a split table, as "split-tables:list" shows it: an existing instance, or one
 * that must exist and is missing.
 */
final readonly class InstanceStatus
{
    public const string CURRENT = 'current';
    public const string AHEAD   = 'ahead';
    public const string PAST    = 'past';
    public const string OTHER   = 'other';

    /**
     * @param string       $position    current, ahead (a later period), past or other (non-periodic)
     * @param list<string> $differences what a plan would change for it to match the template
     */
    public function __construct(
        public string $splitTable,
        public string $table,
        public string $key,
        public bool $exists,
        public bool $required,
        public bool $frozen,
        public bool $evolves,
        public string $position,
        public array $differences = [],
    ) {
    }

    public function describe(): string
    {
        $parts = [];

        if ($this->position === self::CURRENT) {
            $parts[] = 'current';
        }

        if (! $this->exists) {
            $parts[] = 'missing: created by the next apply or split-tables:create';

            return implode(', ', $parts);
        }

        if ($this->frozen) {
            $parts[] = 'frozen';
        } elseif ($this->differences === []) {
            $parts[] = 'matches the template';
        } elseif ($this->evolves) {
            $parts[] = sprintf('differs from the template, the next apply changes it (%d steps)', count($this->differences));
        } else {
            $parts[] = 'differs from the template, kept as it is (not evolved)';
        }

        return implode(', ', $parts);
    }
}
