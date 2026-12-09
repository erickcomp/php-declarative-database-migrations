<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;

final readonly class ApplyResult
{
    /**
     * @param bool     $applied false when the review callback cancelled the apply
     * @param int|null $runId   id of the row in the state table (null when nothing ran)
     */
    public function __construct(
        public Plan $plan,
        public bool $applied,
        public ?int $runId = null,
    ) {
    }
}
