<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Sql;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Execution\ApplyLock;
use ErickComp\DeclarativeDatabaseMigrations\Execution\DestructiveStepsNotAllowed;
use ErickComp\DeclarativeDatabaseMigrations\Execution\LockNotAcquired;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Execution\StalePlan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use ErickComp\DeclarativeDatabaseMigrations\State\RunStatus;
use RuntimeException;

final class StateAndSavedPlanTest extends IntegrationTestCase
{
    private function users(?Closure $extra = null): Database
    {
        return $this->define(static function (Database $s) use ($extra): void {
            $s->table('users', static function (Table $t) use ($extra): void {
                $t->id();
                $t->string('email', 190)->unique();
                $t->string('name', 120);

                if ($extra !== null) {
                    $extra($t);
                }
            });
        });
    }

    private function migrator(?Config $config = null): Migrator
    {
        return new Migrator($this->connection, $config ?? new Config());
    }

    private function save(Database $database): SavedPlan
    {
        $plan = $this->migrator()->plan($database);

        // Through JSON, as plan --out and apply <file> do.
        return SavedPlan::fromJson(SavedPlan::fromPlan($plan, $this->connection, 'def-hash')->toJson());
    }

    public function testApplyIsRecordedInTheStateTable(): void
    {
        $migrator = $this->migrator();
        $result   = $migrator->apply($this->users(), definitionHash: 'abc');

        self::assertTrue($result->applied);
        self::assertNotNull($result->runId);

        $record = $migrator->state()->last();
        self::assertNotNull($record);
        self::assertSame($result->runId, $record->id);
        self::assertSame(RunStatus::Applied, $record->status);
        self::assertSame(Migrator::SOURCE_LIVE, $record->source);
        self::assertSame($result->plan->hash(), $record->planHash);
        self::assertSame('abc', $record->definitionHash);
        self::assertSame(1, $record->stepsTotal);
        self::assertSame(1, $record->stepsDone);
        self::assertSame('create table users', $record->steps[0]['description']);
        self::assertNotNull($record->finishedAt);
        self::assertNotNull($record->durationMs);
        self::assertNull($record->error);

        // The state table is never part of the plan, nor reported as undeclared.
        $plan = $this->plan($this->users());
        self::assertTrue($plan->isEmpty());
        self::assertSame([], $plan->warnings);
        self::assertSame($record->schemaHashAfter, $plan->schemaHash);
        self::assertNotSame($record->schemaHashBefore, $record->schemaHashAfter);
    }

    public function testEmptyPlanRecordsNothing(): void
    {
        $migrator = $this->migrator();
        $migrator->apply($this->users());
        $result = $migrator->apply($this->users());

        self::assertTrue($result->plan->isEmpty());
        self::assertNull($result->runId);
        self::assertCount(1, $migrator->state()->history());
    }

    public function testReviewCanCancel(): void
    {
        $result = $this->migrator()->apply($this->users(), review: static fn (): bool => false);

        self::assertFalse($result->applied);
        self::assertSame([], $this->tableNames());
    }

    public function testDestructivePlanIsRefusedBeforeAnythingIsRecorded(): void
    {
        $migrator = $this->migrator();
        $migrator->apply($this->users(static fn (Table $t) => $t->string('legacy', 10)->nullable()));

        try {
            $migrator->apply($this->users(static fn (Table $t) => $t->dropColumn('legacy')));
            self::fail('Expected DestructiveStepsNotAllowed');
        } catch (DestructiveStepsNotAllowed) {
        }

        self::assertCount(1, $migrator->state()->history());
        self::assertContains('legacy', $this->columnNames('users'));
    }

    public function testSavedPlanAppliesAndConverges(): void
    {
        $saved = $this->save($this->users());

        self::assertCount(1, $saved->steps);
        self::assertSame('def-hash', $saved->definitionHash);

        $migrator = $this->migrator();
        $result   = $migrator->applySaved($saved, $this->users());

        self::assertTrue($result->applied);
        self::assertSame($saved->planHash, $result->plan->hash());
        self::assertSame(Migrator::SOURCE_SAVED, $migrator->state()->last()?->source);
        self::assertSame('def-hash', $migrator->state()->last()?->definitionHash);
        $this->assertConverged($this->users());
    }

    public function testSavedPlanWithPhpBackfillRunsTheCallback(): void
    {
        $this->migrator()->apply($this->users());
        $this->insert('users', [['email' => 'ana@example.com', 'name' => 'Ana'], ['email' => 'bia@example.com', 'name' => 'Bia']]);

        $database = $this->users(static fn (Table $t) => $t->string('slug', 120)->backfill(
            static fn (array $row): string => strtolower((string) $row['name']) . '-slug',
        ));
        $saved = $this->save($database);

        $this->migrator()->applySaved($saved, $database);

        self::assertSame(
            ['ana-slug', 'bia-slug'],
            $this->connection->fetchFirstColumn('SELECT slug FROM users ORDER BY id'),
        );
        $this->assertConverged($database);
    }

    public function testSavedPlanIsRefusedWhenTheDatabaseChanged(): void
    {
        $this->migrator()->apply($this->users());

        $database = $this->users(static fn (Table $t) => $t->string('nickname', 50)->nullable());
        $saved    = $this->save($database);

        // Someone changes the table by hand between plan and apply.
        $this->connection->executeStatement('CREATE INDEX users_name_by_hand ON users (name)');

        try {
            $this->migrator()->applySaved($saved, $database);
            self::fail('Expected StalePlan');
        } catch (StalePlan $e) {
            self::assertStringContainsString('database structure changed', $e->getMessage());
        }

        self::assertNotContains('nickname', $this->columnNames('users'));
    }

    public function testSavedPlanIsRefusedWhenTheDefinitionChanged(): void
    {
        $this->migrator()->apply($this->users());

        $saved = $this->save($this->users(static fn (Table $t) => $t->string('nickname', 50)->nullable()));

        try {
            $this->migrator()->applySaved($saved, $this->users(static fn (Table $t) => $t->string('nickname', 80)->nullable()));
            self::fail('Expected StalePlan');
        } catch (StalePlan $e) {
            self::assertStringContainsString('different plan', $e->getMessage());
        }

        self::assertNotContains('nickname', $this->columnNames('users'));
    }

    public function testSavedPlanIsRefusedWhenTheDataChangesTheStrategy(): void
    {
        $this->migrator()->apply($this->users());

        // Empty table: the column is added as NOT NULL directly.
        $database = $this->users(static fn (Table $t) => $t->string('email_normalized', 190)->backfill(Sql::raw('LOWER(email)')));
        $saved    = $this->save($database);

        // Rows arrive before the apply: now the plan needs a backfill.
        $this->insert('users', [['email' => 'Ana@Example.com', 'name' => 'Ana']]);

        try {
            $this->migrator()->applySaved($saved, $database);
            self::fail('Expected StalePlan');
        } catch (StalePlan $e) {
            self::assertStringContainsString('only in a new plan', $e->getMessage());
        }

        self::assertNotContains('email_normalized', $this->columnNames('users'));
    }

    public function testEditedPlanFileIsRejected(): void
    {
        $plan = $this->migrator()->plan($this->users());
        $json = SavedPlan::fromPlan($plan, $this->connection)->toJson();

        $edited = str_replace('create table users', 'create table userz', $json);

        $this->expectException(StalePlan::class);
        $this->expectExceptionMessage('edited');
        SavedPlan::fromJson($edited);
    }

    public function testSavedPlanAppliedTwiceSaysSo(): void
    {
        $saved = $this->save($this->users());
        $this->migrator()->applySaved($saved, $this->users());

        try {
            $this->migrator()->applySaved($saved, $this->users());
            self::fail('Expected StalePlan');
        } catch (StalePlan $e) {
            self::assertStringContainsString('already applied', $e->getMessage());
        }
    }

    public function testFailedApplyIsRecorded(): void
    {
        $migrator = $this->migrator();
        $migrator->apply($this->users());
        $this->insert('users', [['email' => 'ana@example.com', 'name' => 'Ana']]);

        $database = $this->users(static function (Table $t): void {
            $t->string('nickname', 50)->nullable();
            $t->string('slug', 120)->backfill(static fn (): string => throw new RuntimeException('boom'));
        });

        try {
            $migrator->apply($database);
            self::fail('Expected the backfill to fail');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        $record = $migrator->state()->last();
        self::assertNotNull($record);
        self::assertSame(RunStatus::Failed, $record->status);
        self::assertStringContainsString('boom', (string) $record->error);
        self::assertNotNull($record->finishedAt);

        if ($this->platformIs('mysql')) {
            // DDL commits on its own: the steps before the backfill stay, and are recorded.
            self::assertGreaterThan(0, $record->stepsDone);
            self::assertLessThan($record->stepsTotal, $record->stepsDone);
            self::assertStringContainsString('Stopped after', (string) $record->error);
            self::assertContains('nickname', $this->columnNames('users'));
        } else {
            self::assertSame(0, $record->stepsDone);
            self::assertStringContainsString('Rolled back', (string) $record->error);
            self::assertNotContains('nickname', $this->columnNames('users'));
        }
    }

    public function testHistoryIsNewestFirst(): void
    {
        $migrator = $this->migrator();
        $migrator->apply($this->users());
        $migrator->apply($this->users(static fn (Table $t) => $t->string('nickname', 50)->nullable()));

        $history = $migrator->state()->history();

        self::assertCount(2, $history);
        self::assertGreaterThan($history[1]->id, $history[0]->id);
        self::assertSame('alter table users: add column nickname', $history[0]->steps[0]['description'] ?? null);
    }

    public function testCustomStateTableName(): void
    {
        $config   = new Config(stateTable: 'schema_runs');
        $migrator = $this->migrator($config);
        $migrator->apply($this->users());

        self::assertSame(['schema_runs', 'users'], $this->tableNames());
        self::assertTrue($this->plan($this->users(), $config)->isEmpty());
    }

    public function testLockKeepsASecondApplyOut(): void
    {
        [$first, $second, $cleanup] = $this->twoConnections();

        try {
            $lock = new ApplyLock($first, 'ddm_test_lock');
            $lock->acquire(1);
            self::assertTrue($lock->isHeld());

            $other = new ApplyLock($second, 'ddm_test_lock');

            try {
                $other->acquire(1);
                self::fail('Expected LockNotAcquired');
            } catch (LockNotAcquired $e) {
                self::assertStringContainsString('Another apply is running', $e->getMessage());
            }

            $lock->release();
            $other->acquire(1);
            self::assertTrue($other->isHeld());
            $other->release();
        } finally {
            $cleanup();
        }
    }

    public function testApplyWaitsForTheLock(): void
    {
        [$first, $second, $cleanup] = $this->twoConnections();

        try {
            $config = new Config(lockTimeout: 1);
            $lock   = new ApplyLock($first, 'ddm_apply:' . $config->stateTable);
            $lock->acquire(1);

            try {
                (new Migrator($second, $config))->apply($this->users());
                self::fail('Expected LockNotAcquired');
            } catch (LockNotAcquired) {
            }

            self::assertFalse($second->createSchemaManager()->tablesExist(['users']));

            $lock->release();
            self::assertTrue((new Migrator($second, $config))->apply($this->users())->applied);
        } finally {
            $cleanup();
        }
    }

    /** @return array{Connection, Connection, Closure(): void} */
    private function twoConnections(): array
    {
        if (! $this->platformIs('sqlite')) {
            $first  = self::connect();
            $second = self::connect();

            return [$first, $second, static function () use ($first, $second): void {
                $first->close();
                $second->close();
            }];
        }

        // An in-memory database is private to its connection; two processes need a file.
        $path   = tempnam(sys_get_temp_dir(), 'ddm');
        $first  = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);
        $second = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $path]);

        return [$first, $second, static function () use ($first, $second, $path): void {
            $first->close();
            $second->close();
            @unlink($path);
            @unlink($path . '.ddm-lock');
        }];
    }
}
