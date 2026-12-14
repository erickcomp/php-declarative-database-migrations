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

    /**
     * @param (Closure(Step): void)|null      $onStep    called before each step
     * @param (Closure(Step, int): void)|null $afterStep called after each step, with the number of steps done so far
     * @param int|null                        $runId     the apply in the state table, given to data operations
     */
    public function apply(Plan $plan, bool $allowDestructive = false, ?Closure $onStep = null, ?Closure $afterStep = null, ?int $runId = null): void
    {
        if ($plan->isEmpty()) {
            return;
        }

        self::assertAllowed($plan, $allowDestructive);

        $run = function () use ($plan, $onStep, $afterStep, $runId): void {
            foreach ($plan->steps as $i => $step) {
                if ($onStep !== null) {
                    $onStep($step);
                }

                $this->runStep($step, $runId);

                if ($afterStep !== null) {
                    $afterStep($step, $i + 1);
                }
            }
        };

        if (! $this->runsInOneTransaction()) {
            $run();

            return;
        }

        $this->connection->transactional($run);
    }

    /**
     * @throws DestructiveStepsNotAllowed when the plan has destructive steps and they are not allowed
     */
    public static function assertAllowed(Plan $plan, bool $allowDestructive): void
    {
        if ($plan->hasDestructiveSteps() && ! $allowDestructive) {
            $destructive = array_values(array_filter($plan->steps, static fn (Step $s): bool => $s->destructive));

            throw new DestructiveStepsNotAllowed(sprintf(
                "The plan has %d destructive step(s); nothing was executed. Allow them explicitly to proceed:\n - %s",
                count($destructive),
                implode("\n - ", array_map(static fn (Step $s): string => $s->description, $destructive)),
            ));
        }
    }

    /** Whether the whole plan runs in one transaction (false on MySQL and MariaDB). */
    public function runsInOneTransaction(): bool
    {
        return ! $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function runStep(Step $step, ?int $runId): void
    {
        foreach ($step->checks as $check) {
            $count = $check->count($this->connection);

            if ($count !== 0) {
                throw new NotEmpty($check->describeFailure($count) . ' Nothing was dropped.');
            }
        }

        if ($step->action !== null) {
            ($step->action)($this->connection, $runId);

            return;
        }

        foreach ($step->sql as $i => $sql) {
            $this->connection->executeStatement($sql, $step->params[$i] ?? [], $step->types[$i] ?? []);
        }
    }
}
