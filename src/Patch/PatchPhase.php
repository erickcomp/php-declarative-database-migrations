<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Patch;

use ErickComp\DeclarativeDatabaseMigrations\Plan\Phase;

/** When a data patch runs during apply. */
enum PatchPhase: string
{
    /** Before any schema change, e.g. removing duplicates before a unique index is created. */
    case BeforeSchema = 'before-schema';
    /**
     * After new tables and columns exist (and backfills ran), before columns and tables are dropped:
     * the patch can read a column that the same apply drops and write the columns that replace it.
     */
    case BeforeDrops = 'before-drops';
    /** After every schema change. */
    case AfterSchema = 'after-schema';

    public function planPhase(): Phase
    {
        return match ($this) {
            self::BeforeSchema => Phase::PatchBeforeSchema,
            self::BeforeDrops  => Phase::PatchBeforeDrops,
            self::AfterSchema  => Phase::PatchAfterSchema,
        };
    }

    public function describe(): string
    {
        return str_replace('-', ' ', $this->value);
    }
}
