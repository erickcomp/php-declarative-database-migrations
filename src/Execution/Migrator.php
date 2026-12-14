<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Execution;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Patch\AppliedPatch;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatchTable;
use ErickComp\DeclarativeDatabaseMigrations\Patch\PatchStatus;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SchemaFingerprint;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SkipDestructive;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SplitTablePlanner;
use ErickComp\DeclarativeDatabaseMigrations\SplitTables\InstanceStatus;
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
    public const string SOURCE_SPLIT_TABLES_CREATE = 'split-tables:create';
    public const string SOURCE_SPLIT_TABLES_DROP   = 'split-tables:drop';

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

    public function patches(): DataPatchTable
    {
        return new DataPatchTable($this->connection, $this->config->patchesTable);
    }

    /**
     * Every declared data patch with its status, then those recorded as applied that no file
     * declares anymore.
     *
     * @return list<PatchStatus>
     */
    public function patchStatus(Database $database): array
    {
        $applied = $this->patches()->applied();
        $status  = [];

        $declared = $database->dataPatches();
        ksort($declared, SORT_STRING);

        foreach ($declared as $id => $patch) {
            $done     = $applied[$id] ?? null;
            $status[] = new PatchStatus(
                $id,
                match (true) {
                    $done === null                             => PatchStatus::PENDING,
                    $done->hash !== $patch->hash               => PatchStatus::CHANGED,
                    $done->how === AppliedPatch::HOW_MARKED    => PatchStatus::MARKED,
                    default                                    => PatchStatus::APPLIED,
                },
                $patch->patch->phase(),
                $done,
            );
        }

        foreach ($applied as $id => $done) {
            if (! isset($declared[$id])) {
                $status[] = new PatchStatus($id, PatchStatus::NO_FILE, null, $done);
            }
        }

        return $status;
    }

    /**
     * Records data patches as applied without running them, for changes already made by hand.
     * Patches already recorded are left as they are.
     *
     * @param list<string> $ids
     *
     * @return list<string> the ids recorded now
     */
    public function markPatchesApplied(Database $database, array $ids): array
    {
        $declared = $database->dataPatches();

        foreach ($ids as $id) {
            if (! isset($declared[$id])) {
                throw new DefinitionException(sprintf('Data patch %s is not declared in the patch paths; nothing was marked.', $id));
            }
        }

        return $this->lock->synchronized(function () use ($ids, $declared): array {
            $table   = $this->patches();
            $applied = $table->applied();
            $marked  = [];

            foreach (array_unique($ids) as $id) {
                if (isset($applied[$id])) {
                    continue;
                }

                $table->record($id, $declared[$id]->hash, AppliedPatch::HOW_MARKED);
                $marked[] = $id;
            }

            return $marked;
        }, $this->config->lockTimeout);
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
     * Creates the instances the split tables require now and nothing else (no ALTER, no drop),
     * under the apply lock and recorded in the state table. For a cron job between deploys.
     *
     * @param list<string>               $names  split tables; empty for all
     * @param int|null                   $ahead  periods ahead to create this time, instead of ensureAhead
     * @param (Closure(Plan): bool)|null $review
     * @param (Closure(Step): void)|null $onStep
     */
    public function createSplitTables(
        Database $database,
        array $names = [],
        ?int $ahead = null,
        ?Closure $review = null,
        ?Closure $onStep = null,
        ?string $definitionHash = null,
        ?DateTimeImmutable $now = null,
    ): ApplyResult {
        return $this->lock->synchronized(function () use ($database, $names, $ahead, $review, $onStep, $definitionHash, $now): ApplyResult {
            $plan = (new SplitTablePlanner($this->connection, $this->config))->creation($database, $names, $ahead, $now);

            return $this->run($plan, self::SOURCE_SPLIT_TABLES_CREATE, false, $review, $onStep, $definitionHash);
        }, $this->config->lockTimeout);
    }

    /**
     * Drops old instances of a split table: always destructive, so $review should ask.
     *
     * @param list<string>               $keys   instances to drop, such as 2019; or $before
     * @param (Closure(Plan): bool)|null $review
     * @param (Closure(Step): void)|null $onStep
     */
    public function dropSplitTables(
        Database $database,
        string $name,
        array $keys = [],
        ?string $before = null,
        ?Closure $review = null,
        ?Closure $onStep = null,
        ?string $definitionHash = null,
        ?DateTimeImmutable $now = null,
    ): ApplyResult {
        return $this->lock->synchronized(function () use ($database, $name, $keys, $before, $review, $onStep, $definitionHash, $now): ApplyResult {
            $plan = (new SplitTablePlanner($this->connection, $this->config))->drop($database, $name, $keys, $before, $now);

            return $this->run($plan, self::SOURCE_SPLIT_TABLES_DROP, true, $review, $onStep, $definitionHash);
        }, $this->config->lockTimeout);
    }

    /**
     * @param list<string> $names split tables; empty for all
     *
     * @return list<InstanceStatus>
     */
    public function splitTableStatus(Database $database, array $names = [], ?DateTimeImmutable $now = null): array
    {
        return (new SplitTablePlanner($this->connection, $this->config))->status($database, $names, $now);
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
                $runId,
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
