<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use Closure;
use Doctrine\DBAL\Connection;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlLoader;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Executor;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Execution\NotEmpty;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatch;
use ErickComp\DeclarativeDatabaseMigrations\Patch\PatchPhase;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Phase;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;
use ErickComp\DeclarativeDatabaseMigrations\Plan\PlanningException;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SkipDestructive;

final class RequireEmptyTest extends IntegrationTestCase
{
    /** users with a nullable old_hash column, plus whatever $extra declares */
    private function users(?Closure $extra = null, ?Closure $more = null): Database
    {
        return $this->define(static function (Database $s) use ($extra, $more): void {
            $s->table('users', static function (Table $t) use ($extra): void {
                $t->id();
                $t->string('email', 190);

                if ($extra !== null) {
                    $extra($t);
                } else {
                    $t->string('old_hash', 64)->nullable();
                }
            });

            if ($more !== null) {
                $more($s);
            }
        });
    }

    private function dropOldHash(?Closure $more = null): Database
    {
        return $this->users(static fn (Table $t) => $t->dropColumn('old_hash', requireEmpty: true), $more);
    }

    private static function patch(Closure $apply): DataPatch
    {
        return new class ($apply) extends DataPatch {
            public function __construct(private readonly Closure $run)
            {
            }

            public function phase(): PatchPhase
            {
                return PatchPhase::BeforeDrops;
            }

            public function apply(Connection $db): void
            {
                ($this->run)($db);
            }
        };
    }

    public function testDropsAColumnThatHoldsOnlyNulls(): void
    {
        $this->apply($this->users());
        $this->insert('users', [['email' => 'a@example.com'], ['email' => 'b@example.com', 'old_hash' => null]]);

        $plan = $this->plan($this->dropOldHash());

        self::assertCount(1, $plan->steps);
        self::assertSame(Phase::Contract, $plan->steps[0]->phase);
        self::assertCount(1, $plan->steps[0]->checks);
        self::assertStringContainsString('requireEmpty: column users.old_hash must be empty, checked again on apply', $plan->toText());
        self::assertStringContainsString('-- requireEmpty: SELECT COUNT(*) FROM', implode("\n", $plan->toSql()));

        $this->apply($this->dropOldHash(), allowDestructive: true);

        self::assertNotContains('old_hash', $this->columnNames('users'));
        $this->assertConverged($this->dropOldHash());
    }

    public function testPlanningFailsWhenTheColumnHoldsValues(): void
    {
        $this->apply($this->users());
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x'], ['email' => 'b@example.com', 'old_hash' => '']]);

        try {
            $this->plan($this->dropOldHash());
            self::fail('A column with values was planned to be dropped.');
        } catch (PlanningException $e) {
            self::assertStringContainsString('Column users.old_hash has 2 non-null value(s); requireEmpty: true forbids dropping it.', $e->getMessage());
        }

        self::assertContains('old_hash', $this->columnNames('users'));
    }

    public function testNotNullColumnGetsAHint(): void
    {
        $this->apply($this->users(static fn (Table $t) => $t->string('old_hash', 64)));
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x']]);

        $this->expectException(PlanningException::class);
        $this->expectExceptionMessage('It is NOT NULL, so every row has a value');
        $this->plan($this->dropOldHash());
    }

    public function testNotNullColumnOfAnEmptyTableIsDropped(): void
    {
        $this->apply($this->users(static fn (Table $t) => $t->string('old_hash', 64)));

        $this->apply($this->dropOldHash(), allowDestructive: true);

        self::assertNotContains('old_hash', $this->columnNames('users'));
    }

    public function testApplyChecksAgainBeforeTheDrop(): void
    {
        $this->apply($this->users());
        $plan = $this->plan($this->dropOldHash());

        // Written between plan and apply.
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x']]);

        try {
            (new Executor($this->connection))->apply($plan, allowDestructive: true);
            self::fail('The drop ran although the column holds a value.');
        } catch (NotEmpty $e) {
            self::assertStringContainsString('Column users.old_hash has 1 non-null value(s)', $e->getMessage());
            self::assertStringContainsString('Nothing was dropped.', $e->getMessage());
        }

        self::assertContains('old_hash', $this->columnNames('users'));
        self::assertSame('x', $this->connection->fetchOne('SELECT old_hash FROM users'));
    }

    public function testAllowDestructiveDoesNotOverrideRequireEmpty(): void
    {
        $this->apply($this->users());
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x']]);

        $this->expectException(PlanningException::class);
        $this->apply($this->dropOldHash(), allowDestructive: true);
    }

    public function testSkippedDropIsNotChecked(): void
    {
        $this->apply($this->users());
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x']]);

        $plan = (new Planner($this->connection, new Config()))->plan($this->dropOldHash(), skip: SkipDestructive::only(['users.old_hash']));

        self::assertTrue($plan->isEmpty());
        self::assertSame(['drop column users.old_hash'], $plan->skipped);
    }

    public function testDropOfAMissingColumnIsNotChecked(): void
    {
        $this->apply($this->users(static fn (Table $t) => $t->string('other', 10)->nullable()));

        $this->assertConverged($this->users(static function (Table $t): void {
            $t->string('other', 10)->nullable();
            $t->dropColumn('old_hash', requireEmpty: true);
        }));
    }

    public function testOnlyTheColumnsMarkedRequireEmptyAreChecked(): void
    {
        $this->apply($this->users(static function (Table $t): void {
            $t->string('old_hash', 64)->nullable();
            $t->string('legacy', 10)->nullable();
        }));
        $this->insert('users', [['email' => 'a@example.com', 'legacy' => 'kept']]);

        $database = $this->users(static function (Table $t): void {
            $t->dropColumn('old_hash', requireEmpty: true);
            $t->dropColumn('legacy');
        });
        $plan = $this->apply($database, allowDestructive: true);

        self::assertCount(1, $plan->steps[0]->checks);
        self::assertEqualsCanonicalizing(['email', 'id'], $this->columnNames('users'));
    }

    public function testPendingDataPatchThatEmptiesTheColumnTurnsTheFailureIntoAWarning(): void
    {
        $migrator = new Migrator($this->connection, new Config());
        $migrator->apply($this->users());
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x']]);

        $database = $this->dropOldHash(static fn (Database $s) => $s->dataPatch(
            'clear_old_hash',
            self::patch(static fn (Connection $db) => $db->executeStatement('UPDATE users SET old_hash = NULL')),
            'hash',
        ));

        $plan = $migrator->plan($database);
        self::assertStringContainsString('A pending data patch runs before the drop', implode("\n", $plan->warnings));

        $migrator->apply($database, allowDestructive: true);

        self::assertNotContains('old_hash', $this->columnNames('users'));
    }

    public function testPendingDataPatchThatLeavesValuesStopsTheApply(): void
    {
        $migrator = new Migrator($this->connection, new Config());
        $migrator->apply($this->users());
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x']]);

        $database = $this->dropOldHash(static fn (Database $s) => $s->dataPatch('noop', self::patch(static fn () => null), 'hash'));

        try {
            $migrator->apply($database, allowDestructive: true);
            self::fail('The drop ran although the column holds a value.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Column users.old_hash has 1 non-null value(s)', $e->getMessage());
        }

        self::assertContains('old_hash', $this->columnNames('users'));
    }

    public function testDropsAnEmptyTable(): void
    {
        $sessions = static fn (Database $s) => $s->table('old_sessions', static function (Table $t): void {
            $t->id();
        });
        $this->apply($this->users(more: $sessions));

        $database = $this->users(more: static fn (Database $s) => $s->dropTable('old_sessions', requireEmpty: true));
        $plan     = $this->plan($database);

        self::assertSame('drop table old_sessions (requireEmpty)', $plan->steps[0]->description);
        self::assertStringContainsString('requireEmpty: table old_sessions must be empty', $plan->toText());

        $this->apply($database, allowDestructive: true);

        self::assertSame(['users'], $this->tableNames());
    }

    public function testTableWithRowsIsNotDropped(): void
    {
        $sessions = static fn (Database $s) => $s->table('old_sessions', static function (Table $t): void {
            $t->id();
            $t->string('token', 10)->nullable();
        });
        $this->apply($this->users(more: $sessions));
        $this->insert('old_sessions', [['token' => null]]);

        $database = $this->users(more: static fn (Database $s) => $s->dropTable('old_sessions', requireEmpty: true));

        try {
            $this->plan($database);
            self::fail('A table with rows was planned to be dropped.');
        } catch (PlanningException $e) {
            self::assertStringContainsString('Table old_sessions has 1 row(s); requireEmpty: true forbids dropping it.', $e->getMessage());
        }

        self::assertContains('old_sessions', $this->tableNames());
    }

    public function testApplyChecksTheTableAgain(): void
    {
        $this->apply($this->users(more: static fn (Database $s) => $s->table('old_sessions', static function (Table $t): void {
            $t->id();
            $t->string('token', 10)->nullable();
        })));
        $plan = $this->plan($this->users(more: static fn (Database $s) => $s->dropTable('old_sessions', requireEmpty: true)));

        $this->insert('old_sessions', [['token' => 'x']]);

        $this->expectException(NotEmpty::class);
        $this->expectExceptionMessage('Table old_sessions has 1 row(s)');

        try {
            (new Executor($this->connection))->apply($plan, allowDestructive: true);
        } finally {
            self::assertContains('old_sessions', $this->tableNames());
        }
    }

    public function testSavedPlanKeepsTheChecks(): void
    {
        $this->apply($this->users());
        $plan  = $this->plan($this->dropOldHash());
        $saved = SavedPlan::fromJson(SavedPlan::fromPlan($plan, $this->connection)->toJson());

        self::assertSame($plan->steps[0]->toArray()['checks'], $saved->steps[0]['checks']);
        self::assertEquals($plan->steps[0]->checks, $saved->toPlan()->steps[0]->checks);
    }

    public function testRequireEmptyMustBeABoolean(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('dropColumn(): requireEmpty must be true or false.');

        $this->users(static fn (Table $t) => $t->dropColumn('old_hash', requireEmpty: 'yes'));
    }

    public function testUnknownNamedArgumentIsRejected(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('dropTable(): unknown named argument "ifEmpty"; the only one is requireEmpty.');

        $this->define(static fn (Database $s) => $s->dropTable('old_sessions', ifEmpty: true));
    }

    public function testSeveralColumnsAtOnce(): void
    {
        $this->apply($this->users(static function (Table $t): void {
            $t->string('a', 10)->nullable();
            $t->string('b', 10)->nullable();
        }));

        $plan = $this->plan($this->users(static fn (Table $t) => $t->dropColumn('a', 'b', requireEmpty: true)));

        self::assertCount(2, $plan->steps[0]->checks);
    }

    public function testDbmlRequireEmpty(): void
    {
        $this->apply($this->users(more: static fn (Database $s) => $s->table('old_sessions', static fn (Table $t) => $t->id())));
        $this->insert('users', [['email' => 'a@example.com', 'old_hash' => 'x']]);

        $dbml = <<<'DBML'
            Table users {
              id bigint [pk, increment]
              email varchar(190) [not null]
            }

            /* @ddm
            Table users {
              dropped {
                column old_hash varchar(64) { dropped [at: '2026-12-14', require_empty] }
              }
            }

            dropped Table old_sessions {
              history { dropped [require_empty] }
            }
            */
            DBML;

        $database = new Database();
        (new DbmlLoader())->load($dbml, 'schema.dbml', $database);

        self::assertTrue($database->getTable('users')?->columnDropRequiresEmpty('old_hash'));
        self::assertTrue($database->tableDropRequiresEmpty('old_sessions'));

        $this->expectException(PlanningException::class);
        $this->expectExceptionMessage('Column users.old_hash has 1 non-null value(s)');
        $this->plan($database);
    }

    public function testDbmlRequireEmptyOnlyOnDroppedLines(): void
    {
        $dbml = <<<'DBML'
            Table users {
              id bigint [pk, increment]
              hash varchar(64)
            }

            /* @ddm
            Table users {
              column hash { created as old_hash varchar(64) [require_empty] }
            }
            */
            DBML;

        $this->expectException(DbmlException::class);
        $this->expectExceptionMessage('require_empty only goes on a "dropped" line.');

        (new DbmlLoader())->load($dbml, 'schema.dbml', new Database());
    }
}
