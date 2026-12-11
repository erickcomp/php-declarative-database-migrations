<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Execution\DestructiveStepsNotAllowed;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Plan\PlanningException;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SkipDestructive;

final class SkipDestructiveTest extends IntegrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->apply($this->define(static function (Database $s): void {
            $s->table('users', static function (Table $t): void {
                $t->id();
                $t->string('email', 190);
                $t->string('legacy_code', 30)->nullable();
                $t->string('nickname', 100)->nullable();
            });
            $s->table('products', static fn (Table $t) => $t->id());
            $s->table('tabs', static fn (Table $t) => $t->id());
        }));
    }

    private function cleanup(): Database
    {
        return $this->define(static function (Database $s): void {
            $s->table('users', static function (Table $t): void {
                $t->id();
                $t->string('email', 190);
                $t->string('nickname', 50)->nullable(); // narrower
                $t->dropColumn('legacy_code');
            });
            $s->dropTable('products', 'tabs');
        });
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->connection, new Config());
    }

    /** @return list<string> */
    private function userTables(): array
    {
        return array_values(array_diff($this->tableNames(), ['ddm_schema_state']));
    }

    private function descriptions(array $steps): array
    {
        return array_map(static fn ($s) => $s->description, $steps);
    }

    public function testNamedStepsStayPendingAndTheRestRuns(): void
    {
        $result = $this->migrator()->apply(
            $this->cleanup(),
            allowDestructive: true,
            skip: SkipDestructive::fromList('products, users.legacy_code'),
        );

        self::assertSame(['drop column users.legacy_code', 'drop table products'], $result->plan->skipped);
        self::assertSame(['products', 'users'], $this->userTables());
        self::assertContains('legacy_code', $this->columnNames('users'));

        $next = $this->plan($this->cleanup());
        self::assertContains('drop table products', $this->descriptions($next->steps));
        self::assertContains('alter table users: drop column legacy_code', $this->descriptions($next->steps));

        $record = $this->migrator()->state()->last();
        self::assertNotNull($record);
        self::assertSame(['drop column users.legacy_code', 'drop table products'], $record->skipped());
    }

    public function testSkippingEveryDestructiveStepNeedsNoPermission(): void
    {
        $result = $this->migrator()->apply($this->cleanup(), skip: SkipDestructive::all());

        self::assertSame(
            ['drop column users.legacy_code', 'narrow column users.nickname', 'drop table products', 'drop table tabs'],
            $result->plan->skipped,
        );
        self::assertTrue($result->plan->isEmpty());
        self::assertSame(['products', 'tabs', 'users'], $this->userTables());
    }

    public function testTheOtherDestructiveStepsStillNeedPermission(): void
    {
        $this->expectException(DestructiveStepsNotAllowed::class);

        $this->migrator()->apply($this->cleanup(), skip: SkipDestructive::only(['products']));
    }

    public function testANameWithoutDestructiveStepIsAnError(): void
    {
        $this->expectException(PlanningException::class);
        $this->expectExceptionMessage('"produtcs" was given to skip, but the plan has no destructive step on it');

        $this->migrator()->apply($this->cleanup(), allowDestructive: true, skip: SkipDestructive::only(['produtcs']));
    }

    public function testSavedPlanStaysValidWhenSkipping(): void
    {
        $saved = SavedPlan::fromPlan($this->plan($this->cleanup()), $this->connection);

        $result = $this->migrator()->applySaved($saved, $this->cleanup(), allowDestructive: true, skip: SkipDestructive::only(['tabs']));

        self::assertSame(['drop table tabs'], $result->plan->skipped);
        self::assertSame(['tabs', 'users'], $this->userTables());
    }
}
