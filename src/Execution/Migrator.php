<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SchemaFingerprint;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SkipDestructive;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;
use ErickComp\DeclarativeDatabaseMigrations\State\StateTable;
use Throwable;

/**
 * Plans and applies under the apply lock, recording every apply in the state table.
 *
 * Planning happens after the lock is taken, so a second deploy that waited for the first
 * plans against what the first one left and never runs a stale plan.
 */
final class Migrator
{
    public const string SOURCE_LIVE  = 'live';
    public const string SOURCE_SAVED = 'saved';

    private readonly StateTable $state;
    private readonly ApplyLock $lock;

    public function __construct(
        private readonly Connection $connection,
        private readonly Config $config = new Config(),
        ?StateTable $state = null,
        ?ApplyLock $lock = null,
    ) {
        $this->state = $state ?? new StateTable($connection, $config->stateTable);
        $this->lock  = $lock ?? new ApplyLock($connection, 'ddm_apply:' . $config->stateTable);
    }

    public function state(): StateTable
    {
        return $this->state;
    }

    public function plan(Database $database, ?DateTimeImmutable $now = null, ?SkipDestructive $skip = null): Plan
    {
        return (new Planner($this->connection, $this->config))->plan($database, $now, $skip);
    }

    /**
     * Plans and applies in one go.
     *
     * @param (Closure(Plan): bool)|null $review    called with the plan before anything runs (to show it
     *                                              and ask for confirmation); false cancels the apply
     * @param (Closure(Step): void)|null $onStep    called before each step
     * @param string|null                $definitionHash {@see \ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader::fingerprint()}
     * @param SkipDestructive|null       $skip      destructive steps to leave pending
     */
    public function apply(
        Database $database,
        bool $allowDestructive = false,
        ?Closure $review = null,
        ?Closure $onStep = null,
        ?string $definitionHash = null,
        ?DateTimeImmutable $now = null,
        ?SkipDestructive $skip = null,
    ): ApplyResult {
        return $this->lock->synchronized(function () use ($database, $allowDestructive, $review, $onStep, $definitionHash, $now, $skip): ApplyResult {
            $plan = $this->plan($database, $now, $skip);

            return $this->run($plan, self::SOURCE_LIVE, $allowDestructive, $review, $onStep, $definitionHash);
        }, $this->config->lockTimeout);
    }

    /**
     * Applies a saved plan, after checking that it still is what planning now would give.
     * The definition is needed because data operations (PHP backfills) and statements that
     * depend on the live table (SQL Server default constraints) are rebuilt from it; the
     * check guarantees that what runs is what was saved.
     *
     * @param (Closure(Plan): bool)|null $review
     * @param (Closure(Step): void)|null $onStep
     *
     * @throws StalePlan
     */
    public function applySaved(
        SavedPlan $saved,
        Database $database,
        bool $allowDestructive = false,
        ?Closure $review = null,
        ?Closure $onStep = null,
        ?string $definitionHash = null,
        ?DateTimeImmutable $now = null,
        ?SkipDestructive $skip = null,
    ): ApplyResult {
        return $this->lock->synchronized(function () use ($saved, $database, $allowDestructive, $review, $onStep, $definitionHash, $now, $skip): ApplyResult {
            $plan = $this->plan($database, $now);

            try {
                $saved->assertMatches($plan, $this->connection);
            } catch (StalePlan $e) {
                $previous = $this->state->lastRunOf($saved->planHash);

                if ($previous !== null) {
                    throw new StalePlan($e->getMessage() . sprintf(
                        "\nThis plan was already applied on %s (run #%d, %s, %d of %d steps).",
                        $previous->startedAt->format('Y-m-d H:i:s'),
                        $previous->id,
                        $previous->status->value,
                        $previous->stepsDone,
                        $previous->stepsTotal,
                    ), 0, $e);
                }

                throw $e;
            }

            // The saved plan is checked whole; skipping only changes what runs now.
            if ($skip !== null && ! $skip->isNone()) {
                $plan = $this->plan($database, $now, $skip);
            }

            return $this->run($plan, self::SOURCE_SAVED, $allowDestructive, $review, $onStep, $definitionHash ?? $saved->definitionHash);
        }, $this->config->lockTimeout);
    }

    /**
     * @param (Closure(Plan): bool)|null $review
     * @param (Closure(Step): void)|null $onStep
     */
    private function run(Plan $plan, string $source, bool $allowDestructive, ?Closure $review, ?Closure $onStep, ?string $definitionHash): ApplyResult
    {
        if ($review !== null && ! $review($plan)) {
            return new ApplyResult($plan, applied: false);
        }

        if ($plan->isEmpty()) {
            return new ApplyResult($plan, applied: true);
        }

        // Refused before anything is recorded or runs.
        Executor::assertAllowed($plan, $allowDestructive);

        $executor = new Executor($this->connection);

        $this->state->ensureExists();

        $runId         = $this->state->start($plan, $source, $definitionHash);
        $done          = 0;
        $transactional = $executor->runsInOneTransaction();

        try {
            $executor->apply(
                $plan,
                $allowDestructive,
                $onStep,
                function (Step $step, int $stepsDone) use ($runId, $transactional, &$done): void {
                    $done = $stepsDone;

                    // On MySQL and MariaDB every step commits on its own: record how far it got.
                    if (! $transactional) {
                        $this->state->progress($runId, $stepsDone);
                    }
                },
            );
        } catch (Throwable $e) {
            $this->state->fail(
                $runId,
                $transactional ? 0 : $done,
                ($transactional ? 'Rolled back. ' : sprintf('Stopped after %d of %d steps. ', $done, count($plan->steps))) . $e->getMessage(),
                $transactional ? $plan->schemaHash : $this->currentSchemaHash(),
            );

            throw $e;
        }

        $this->state->finish($runId, $done, $this->currentSchemaHash());

        return new ApplyResult($plan, applied: true, runId: $runId);
    }

    private function currentSchemaHash(): ?string
    {
        try {
            return SchemaFingerprint::of($this->connection->createSchemaManager()->introspectTables(), $this->config->ignore);
        } catch (Throwable) {
            return null;
        }
    }
}
