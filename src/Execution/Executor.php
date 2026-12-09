<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;

/**
 * Applies a plan. On PostgreSQL, SQLite and SQL Server, DDL is transactional and the
 * whole plan runs in one transaction. On MySQL and MariaDB every DDL statement commits
 * on its own, so steps run one after the other; each step is idempotent at the plan
 * level, and planning again after a failure picks up from where the database stands.
 */
final readonly class Executor
{
    public function __construct(private Connection $connection)
    {
    }

    /** @param (Closure(Step): void)|null $onStep called before each step */
    public function apply(Plan $plan, bool $allowDestructive = false, ?Closure $onStep = null): void
    {
        if ($plan->isEmpty()) {
            return;
        }

        if ($plan->hasDestructiveSteps() && ! $allowDestructive) {
            $destructive = array_values(array_filter($plan->steps, static fn (Step $s): bool => $s->destructive));

            throw new DestructiveStepsNotAllowed(sprintf(
                "The plan has %d destructive step(s); nothing was executed. Allow them explicitly to proceed:\n - %s",
                count($destructive),
                implode("\n - ", array_map(static fn (Step $s): string => $s->description, $destructive)),
            ));
        }

        $run = function () use ($plan, $onStep): void {
            foreach ($plan->steps as $step) {
                if ($onStep !== null) {
                    $onStep($step);
                }

                $this->runStep($step);
            }
        };

        if ($this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform) {
            $run();

            return;
        }

        $this->connection->transactional($run);
    }

    private function runStep(Step $step): void
    {
        if ($step->action !== null) {
            ($step->action)($this->connection);

            return;
        }

        foreach ($step->sql as $i => $sql) {
            $this->connection->executeStatement($sql, $step->params[$i] ?? [], $step->types[$i] ?? []);
        }
    }
}
