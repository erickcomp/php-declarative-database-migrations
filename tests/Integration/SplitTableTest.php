<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use DateTimeImmutable;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Evolve;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Definition\SplitTable;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Phase;

final class SplitTableTest extends IntegrationTestCase
{
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new DateTimeImmutable('2026-12-09 10:00:00');
    }

    /** @param \Closure(SplitTable): void|null $configure */
    private function logs(bool $withRequestId = false, ?\Closure $configure = null): Database
    {
        return $this->define(static function (Database $s) use ($withRequestId, $configure): void {
            $splitTable = $s->splitTable('log', 'log_{year}', static function (Table $t) use ($withRequestId): void {
                $t->id();
                $t->string('level', 10);
                $t->text('message');
                $t->dateTime('created_at');
                $t->index(['level', 'created_at']);

                if ($withRequestId) {
                    $t->string('request_id', 36)->nullable();
                }
            })->ensureAhead(1);

            if ($configure !== null) {
                $configure($splitTable);
            }
        });
    }

    public function testEnsureAheadCreatesCurrentAndNextYear(): void
    {
        $plan = $this->apply($this->logs(), now: $this->now);

        self::assertSame(['create table log_2026', 'create table log_2027'], array_map(static fn ($s) => $s->description, $plan->steps));
        self::assertSame(['log_2026', 'log_2027'], $this->tableNames());
        $this->assertConverged($this->logs(), now: $this->now);
    }

    public function testInstancesAreNeverDroppedNorReported(): void
    {
        $this->apply($this->logs(), now: new DateTimeImmutable('2024-03-01'));
        $this->apply($this->logs(), now: $this->now);

        $plan = $this->plan($this->logs(), now: $this->now);

        self::assertTrue($plan->isEmpty());
        self::assertSame([], $plan->warnings);
        self::assertSame(['log_2024', 'log_2025', 'log_2026', 'log_2027'], $this->tableNames());
    }

    public function testPastInstancesAreImmutableByDefault(): void
    {
        $this->apply($this->logs(), now: new DateTimeImmutable('2025-06-01'));   // log_2025, log_2026
        $this->apply($this->logs(), now: $this->now);                            // + log_2027

        $plan = $this->apply($this->logs(withRequestId: true), now: $this->now);

        self::assertSame(
            ['alter table log_2026: add column request_id', 'alter table log_2027: add column request_id'],
            array_map(static fn ($s) => $s->description, $plan->steps),
        );
        self::assertSame([Phase::Expand, Phase::Expand], array_map(static fn ($s) => $s->phase, $plan->steps));
        self::assertStringContainsString('log_2025 differs from the template of split table "log"', implode("\n", $plan->notices));
        self::assertNotContains('request_id', $this->columnNames('log_2025'));
        $this->assertConverged($this->logs(withRequestId: true), now: $this->now);
    }

    public function testEvolveSinceAndFreeze(): void
    {
        $this->apply($this->logs(), now: new DateTimeImmutable('2024-06-01'));   // 2024, 2025
        $this->apply($this->logs(), now: $this->now);                            // 2026, 2027

        $database = $this->logs(withRequestId: true, configure: static function (SplitTable $f): void {
            $f->evolve(Evolve::since(2025))->freeze(['2026']);
        });

        $plan = $this->apply($database, now: $this->now);

        self::assertSame(
            ['alter table log_2025: add column request_id', 'alter table log_2027: add column request_id'],
            array_map(static fn ($s) => $s->description, $plan->steps),
        );
        self::assertSame(1, count($plan->notices), 'Only log_2024 is reported; frozen log_2026 is silent.');
    }

    public function testRuntimeApi(): void
    {
        $splitTables = new \ErickComp\DeclarativeDatabaseMigrations\SplitTables\SplitTables($this->connection, $this->logs());

        self::assertSame('log_2026', $splitTables->tableFor('log', $this->now));
        self::assertSame('log_2031', $splitTables->tableFor('log', 2031));
        self::assertSame([], $splitTables->instances('log'));

        self::assertSame('log_2031', $splitTables->ensure('log', 2031));
        self::assertSame('log_2031', $splitTables->ensure('log', '2031'));
        self::assertSame('log_2026', $splitTables->ensure('log', $this->now));

        self::assertSame(['log_2026', 'log_2031'], $splitTables->instances('log'));
        $this->connection->insert('log_2031', ['level' => 'info', 'message' => 'hi', 'created_at' => '2031-01-01 00:00:00']);

        // Tables created at runtime match the template: the plan only creates the missing next year.
        $plan = $this->plan($this->logs(), now: new DateTimeImmutable('2026-01-01'));
        self::assertSame(['create table log_2027'], array_map(static fn ($s) => $s->description, $plan->steps));
        self::assertSame([], $plan->notices);
    }

    public function testIndexNamesArePerInstance(): void
    {
        $this->apply($this->logs(), now: $this->now);

        $indexes = array_map(
            static fn ($i): string => strtolower($i->getObjectName()->getIdentifier()->getValue()),
            $this->connection->createSchemaManager()->introspectTableIndexesByUnquotedName('log_2027'),
        );

        self::assertContains('log_2027_level_created_at_index', $indexes);
    }
}
