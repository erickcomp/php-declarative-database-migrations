<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Plan;

use RuntimeException;

/** The planner refused to build a plan; nothing was executed. */
final class PlanningException extends RuntimeException
{
    /** @param list<string> $problems */
    public static function withProblems(array $problems): self
    {
        return new self("Cannot build a plan:\n - " . implode("\n - ", $problems));
    }
}
