<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

/**
 * Steps run phase by phase, in this order, so that data is never at risk before
 * the new structure is in place.
 */
enum Phase: int
{
    /** Table and column renames. */
    case Rename = 10;
    /** New tables, including new instances of table families. */
    case Create = 20;
    /** Additive and compatible changes on existing tables. */
    case Expand = 30;
    /** Filling existing rows of NOT NULL columns. */
    case Backfill = 40;
    /** Temporary defaults dropped, columns made NOT NULL. */
    case Finalize = 50;
    /** Declared column drops (and pruned columns). */
    case Contract = 60;
    /** Declared table drops (and pruned tables). */
    case Drop = 70;

    public function label(): string
    {
        return strtolower($this->name);
    }
}
