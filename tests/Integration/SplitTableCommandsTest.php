<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use Closure;
use DateTimeImmutable;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\SplitTable;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Phase;
use ErickComp\DeclarativeDatabaseMigrations\Plan\PlanningException;
use ErickComp\DeclarativeDatabaseMigrations\SplitTables\InstanceStatus;

final class SplitTableCommandsTest extends IntegrationTestCase
{
    private DateTimeImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = new DateTimeImmutable('2026-12-09 10:00:00');
    }

    /** @param (Closure(SplitTable): void)|null $configure */
    private function logs(int $ahead = 1, bool $withRequestId = false, ?Closure $configure = null): Database
    {
        return $this->define(static function (Database $s) use ($ahead, $withRequestId, $configure): void {
            $s->table('users', static function (Table $t): void {
                $t->id();
            });

            $splitTable = $s->splitTable('log', 'log_{year}', static function (Table $t) use ($withRequestId): void {
                $t->id();
                $t->string('message', 200);

                if ($withRequestId) {
                    $t->string('request_id', 36)->nullable();
                }
            })->ensureAhead($ahead);

            if ($configure !== null) {
                $configure($splitTable);
            }
        });
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->connection);
    }

    /** @param list<string> $years */
    private function createLogs(array $years): void
    {
        $splitTables = new \ErickComp\DeclarativeDatabaseMigrations\SplitTables\SplitTables($this->connection, $this->logs());

        foreach ($years as $year) {
            $splitTables->ensure('log', $year);
        }
    }

    public function testCreateMakesOnlyTheMissingTables(): void
    {
        $this->createLogs(['2026']);

        $result = $this->migrator()->createSplitTables($this->logs(), now: $this->now);

        self::assertTrue($result->applied);
        self::assertSame(['create table log_2027'], array_map(static fn ($s) => $s->description, $result->plan->steps));
        self::assertSame(['log_2026', 'log_2027'], $this->logTables());
        self::assertNotContains('users', $this->tableNames(), 'Only split tables are created.');
        self::assertSame(Migrator::SOURCE_SPLIT_TABLES_CREATE, $this->migrator()->state()->history(1)[0]->source);

        $again = $this->migrator()->createSplitTables($this->logs(), now: $this->now);
        self::assertTrue($again->plan->isEmpty());
    }

    public function testCreateNeverAltersExistingTables(): void
    {
        $this->createLogs(['2026', '2027']);

        $result = $this->migrator()->createSplitTables($this->logs(withRequestId: true), now: $this->now);

        self::assertTrue($result->plan->isEmpty());
        self::assertNotContains('request_id', $this->columnNames('log_2027'));
    }

    public function testCreateAheadOverridesEnsureAhead(): void
    {
        $result = $this->migrator()->createSplitTables($this->logs(ahead: 0), ['log'], ahead: 2, now: $this->now);

        self::assertSame(['log_2026', 'log_2027', 'log_2028'], $this->logTables());
        self::assertSame([Phase::Create, Phase::Create, Phase::Create], array_map(static fn ($s) => $s->phase, $result->plan->steps));
    }

    public function testCreateWithoutEnsureAheadSaysSo(): void
    {
        $result = $this->migrator()->createSplitTables($this->logs(ahead: 0), now: $this->now);

        self::assertTrue($result->plan->isEmpty());
        self::assertStringContainsString('requires no table', implode("\n", $result->plan->notices));
    }

    public function testUnknownSplitTable(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('Unknown split table "logs"; declared: log.');

        $this->migrator()->createSplitTables($this->logs(), ['logs'], now: $this->now);
    }

    public function testDropByKeyAndBefore(): void
    {
        $this->createLogs(['2019', '2020', '2021', '2026']);
        $this->insert('log_2019', [['message' => 'a'], ['message' => 'b']]);

        $result = $this->migrator()->dropSplitTables($this->logs(), 'log', ['2019'], now: $this->now);

        self::assertSame(['drop table log_2019 (2 rows)'], array_map(static fn ($s) => $s->description, $result->plan->steps));
        self::assertTrue($result->plan->steps[0]->destructive);
        self::assertSame(['log_2020', 'log_2021', 'log_2026'], $this->logTables());
        self::assertSame(Migrator::SOURCE_SPLIT_TABLES_DROP, $this->migrator()->state()->history(1)[0]->source);

        $this->migrator()->dropSplitTables($this->logs(), 'log_{year}', before: '2022', now: $this->now);

        self::assertSame(['log_2026'], $this->logTables());
    }

    public function testDropRefusesCurrentAndRequiredPeriods(): void
    {
        $this->createLogs(['2026', '2027', '2030']);

        foreach (['2026', '2027', '2030'] as $key) {
            try {
                $this->migrator()->dropSplitTables($this->logs(), 'log', [$key], now: $this->now);
                self::fail('Dropping log_' . $key . ' should be refused.');
            } catch (PlanningException $e) {
                self::assertStringContainsString('would create it again, empty', $e->getMessage());
            }
        }

        self::assertSame(['log_2026', 'log_2027', 'log_2030'], $this->logTables());
    }

    public function testDropRefusesMissingAndMalformedKeysWithoutDroppingAnything(): void
    {
        $this->createLogs(['2019']);

        try {
            $this->migrator()->dropSplitTables($this->logs(), 'log', ['2019', '2018', 'abc'], now: $this->now);
            self::fail('Expected a planning error.');
        } catch (PlanningException $e) {
            self::assertStringContainsString('log_2018 does not exist', $e->getMessage());
            self::assertStringContainsString('Key "abc" does not fit', $e->getMessage());
        }

        self::assertSame(['log_2019'], $this->logTables());
    }

    public function testDropOfAFrozenInstanceIsAllowedWithANotice(): void
    {
        $this->createLogs(['2019']);
        $database = $this->logs(configure: static fn (SplitTable $s) => $s->freeze(['2019']));

        $result = $this->migrator()->dropSplitTables($database, 'log', ['2019'], now: $this->now);

        self::assertSame([], $this->logTables());
        self::assertStringContainsString('2019 is in freeze()', implode("\n", $result->plan->notices));
    }

    public function testDropCanBeCancelled(): void
    {
        $this->createLogs(['2019']);

        $result = $this->migrator()->dropSplitTables($this->logs(), 'log', ['2019'], review: static fn () => false, now: $this->now);

        self::assertFalse($result->applied);
        self::assertSame(['log_2019'], $this->logTables());
    }

    public function testStatus(): void
    {
        $this->createLogs(['2019', '2024', '2026']);
        $this->connection->executeStatement($this->connection->getDatabasePlatform()->getDropTableSQL('log_2024'));
        $this->connection->executeStatement('CREATE TABLE log_2024 (id INT NOT NULL, PRIMARY KEY (id))');

        $database = $this->logs(configure: static fn (SplitTable $s) => $s->freeze(['2019']));
        $status   = $this->migrator()->splitTableStatus($database, now: $this->now);

        $byTable = [];

        foreach ($status as $row) {
            $byTable[$row->table] = $row;
        }

        self::assertSame(['log_2019', 'log_2024', 'log_2026', 'log_2027'], array_keys($byTable));
        self::assertSame('frozen', $byTable['log_2019']->describe());
        self::assertSame('differs from the template, kept as it is (not evolved)', $byTable['log_2024']->describe());
        self::assertSame(InstanceStatus::CURRENT, $byTable['log_2026']->position);
        self::assertSame('current, matches the template', $byTable['log_2026']->describe());
        self::assertFalse($byTable['log_2027']->exists);
        self::assertSame(InstanceStatus::AHEAD, $byTable['log_2027']->position);
        self::assertStringStartsWith('missing', $byTable['log_2027']->describe());
    }

    /** @return list<string> */
    private function logTables(): array
    {
        return array_values(array_filter($this->tableNames(), static fn (string $t): bool => str_starts_with($t, 'log_')));
    }
}
