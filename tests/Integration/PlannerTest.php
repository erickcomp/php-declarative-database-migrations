<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Config\UndeclaredPolicy;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Sql;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Execution\DestructiveStepsNotAllowed;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Phase;
use ErickComp\DeclarativeDatabaseMigrations\Plan\PlanningException;

final class PlannerTest extends IntegrationTestCase
{
    private function blog(?\Closure $extraUsers = null): Database
    {
        return $this->define(static function (Database $s) use ($extraUsers): void {
            $s->table('users', static function (Table $t) use ($extraUsers): void {
                $t->id();
                $t->string('email', 190)->unique();
                $t->string('name', 120);
                $t->string('status', 20)->default('active');
                $t->timestamps();
                $t->index(['status', 'created_at']);

                if ($extraUsers !== null) {
                    $extraUsers($t);
                }
            });

            $s->table('posts', static function (Table $t): void {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('title');
                $t->text('body')->nullable();
                $t->boolean('published')->default(false);
                $t->timestamps();
            });
        });
    }

    public function testCreatesTablesAndConverges(): void
    {
        $plan = $this->apply($this->blog());

        self::assertSame(['create table users', 'create table posts'], array_map(static fn ($s) => $s->description, $plan->steps));
        self::assertSame(['posts', 'users'], $this->tableNames());
        $this->assertConverged($this->blog());
    }

    public function testAddsNullableColumnWithoutTouchingData(): void
    {
        $this->apply($this->blog());
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana']]);

        $database = $this->blog(static fn (Table $t) => $t->string('nickname', 50)->nullable());
        $plan     = $this->apply($database);

        self::assertCount(1, $plan->steps);
        self::assertSame(Phase::Expand, $plan->steps[0]->phase);
        self::assertFalse($plan->steps[0]->destructive);
        self::assertSame('Ana', $this->connection->fetchOne('SELECT name FROM users'));
        $this->assertConverged($database);
    }

    public function testRemovedColumnIsOnlyReportedUntilDropped(): void
    {
        $this->apply($this->blog(static fn (Table $t) => $t->string('legacy_code', 30)->nullable()));

        $plan = $this->plan($this->blog());
        self::assertTrue($plan->isEmpty());
        self::assertStringContainsString('users.legacy_code exists but is not declared', implode("\n", $plan->warnings));

        $database = $this->blog(static fn (Table $t) => $t->dropColumn('legacy_code'));
        $plan     = $this->plan($database);

        self::assertCount(1, $plan->steps);
        self::assertSame(Phase::Contract, $plan->steps[0]->phase);
        self::assertTrue($plan->steps[0]->destructive);

        try {
            $this->apply($database);
            self::fail('Destructive steps ran without permission.');
        } catch (DestructiveStepsNotAllowed) {
        }

        self::assertContains('legacy_code', $this->columnNames('users'));

        $this->apply($database, allowDestructive: true);
        self::assertNotContains('legacy_code', $this->columnNames('users'));
        $this->assertConverged($database);
    }

    public function testDroppingAnIndexedColumnDropsItsUndeclaredIndexFirst(): void
    {
        $this->apply($this->blog(static function (Table $t): void {
            $t->string('legacy_code', 30)->nullable();
            $t->index('legacy_code');
        }));

        $database = $this->blog(static fn (Table $t) => $t->dropColumn('legacy_code'));
        $this->apply($database, allowDestructive: true);

        self::assertNotContains('legacy_code', $this->columnNames('users'));
        $this->assertConverged($database);
    }

    public function testDroppingAColumnWithDefault(): void
    {
        $this->apply($this->blog(static fn (Table $t) => $t->integer('score')->default(10)));
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana']]);

        $database = $this->blog(static fn (Table $t) => $t->dropColumn('score'));
        $this->apply($database, allowDestructive: true);

        self::assertNotContains('score', $this->columnNames('users'));
        $this->assertConverged($database);
    }

    public function testDeprecatedColumnBecomesNullable(): void
    {
        $this->apply($this->blog(static fn (Table $t) => $t->string('legacy_code', 30)));
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana', 'legacy_code' => 'X']]);

        $database = $this->blog(static fn (Table $t) => $t->string('legacy_code', 30)->deprecated());
        $plan     = $this->apply($database);

        self::assertFalse($plan->hasDestructiveSteps());
        $this->insert('users', [['email' => 'b@example.com', 'name' => 'Bia']]);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM users'));
        $this->assertConverged($database);
    }

    public function testRenamedColumnKeepsData(): void
    {
        $this->apply($this->blog());
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana']]);

        $renamed = $this->define(static function (Database $s): void {
            $s->table('users', static function (Table $t): void {
                $t->id();
                $t->string('email', 190)->unique();
                $t->string('full_name', 120)->renamedFrom('name');
                $t->string('status', 20)->default('active');
                $t->timestamps();
                $t->index(['status', 'created_at']);
            });
            $s->table('posts', static function (Table $t): void {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('title');
                $t->text('body')->nullable();
                $t->boolean('published')->default(false);
                $t->timestamps();
            });
        });

        $plan = $this->apply($renamed);

        self::assertSame(Phase::Rename, $plan->steps[0]->phase);
        self::assertFalse($plan->hasDestructiveSteps());
        self::assertSame('Ana', $this->connection->fetchOne('SELECT full_name FROM users'));
        $this->assertConverged($renamed);
    }

    public function testNewNotNullColumnWithoutBackfillIsRefusedWhenTableHasRows(): void
    {
        $this->apply($this->blog());
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana']]);

        $this->expectException(PlanningException::class);
        $this->expectExceptionMessage('users.is_vip is new, NOT NULL and without a default');

        $this->plan($this->blog(static fn (Table $t) => $t->boolean('is_vip')));
    }

    public function testNewNotNullColumnOnEmptyTableNeedsNoBackfill(): void
    {
        $this->apply($this->blog());

        $database = $this->blog(static fn (Table $t) => $t->boolean('is_vip'));
        $this->apply($database);
        $this->assertConverged($database);
    }

    public function testLiteralBackfill(): void
    {
        $this->apply($this->blog());
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana'], ['email' => 'b@example.com', 'name' => 'Bia']]);

        $database = $this->blog(static fn (Table $t) => $t->string('tier', 10)->backfill('basic'));
        $plan     = $this->apply($database);

        self::assertSame([Phase::Expand, Phase::Finalize], array_map(static fn ($s) => $s->phase, $plan->steps));
        self::assertSame(['basic', 'basic'], $this->connection->fetchFirstColumn('SELECT tier FROM users ORDER BY id'));
        $this->assertConverged($database);

        // The temporary default is gone: an insert without the column must fail.
        $this->expectException(\Doctrine\DBAL\Exception::class);
        $this->insert('users', [['email' => 'c@example.com', 'name' => 'Caio']]);
    }

    public function testExpressionBackfillInBatches(): void
    {
        $this->apply($this->blog());
        $this->insert('users', array_map(
            static fn (int $i): array => ['email' => "User{$i}@Example.com", 'name' => "User {$i}"],
            range(1, 7),
        ));

        $database = $this->blog(static fn (Table $t) => $t->string('email_normalized', 190)->backfill(Sql::raw('LOWER(email)'), batchSize: 3));
        $plan     = $this->apply($database);

        self::assertSame([Phase::Expand, Phase::Backfill, Phase::Finalize], array_map(static fn ($s) => $s->phase, $plan->steps));
        self::assertSame('user7@example.com', $this->connection->fetchOne('SELECT email_normalized FROM users WHERE id = 7'));
        $this->assertConverged($database);
    }

    public function testCallbackBackfill(): void
    {
        $this->apply($this->blog());
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana Lima'], ['email' => 'b@example.com', 'name' => 'Bia Souza']]);

        $database = $this->blog(static fn (Table $t) => $t->string('slug', 120)->backfill(
            static fn (array $row): string => strtolower(str_replace(' ', '-', (string) $row['name'])),
            batchSize: 1,
        ));
        $this->apply($database);

        self::assertSame(['ana-lima', 'bia-souza'], $this->connection->fetchFirstColumn('SELECT slug FROM users ORDER BY id'));
        $this->assertConverged($database);
    }

    public function testExistingNullableColumnBecomesNotNullWithBackfill(): void
    {
        $this->apply($this->blog(static fn (Table $t) => $t->string('country', 2)->nullable()));
        $this->insert('users', [['email' => 'a@example.com', 'name' => 'Ana'], ['email' => 'b@example.com', 'name' => 'Bia', 'country' => 'PT']]);

        try {
            $this->plan($this->blog(static fn (Table $t) => $t->string('country', 2)));
            self::fail('Expected a planning error.');
        } catch (PlanningException $e) {
            self::assertStringContainsString('1 rows hold NULL', $e->getMessage());
        }

        $database = $this->blog(static fn (Table $t) => $t->string('country', 2)->backfill('BR'));
        $this->apply($database);

        self::assertSame(['BR', 'PT'], $this->connection->fetchFirstColumn('SELECT country FROM users ORDER BY id'));
        $this->assertConverged($database);
    }

    public function testUndeclaredTablesAreReportedIgnoredOrPruned(): void
    {
        $this->apply($this->blog());
        $this->connection->executeStatement('CREATE TABLE migrations (id INT NOT NULL, PRIMARY KEY (id))');
        $this->connection->executeStatement('CREATE TABLE tmp_import (id INT NOT NULL, PRIMARY KEY (id))');

        $plan = $this->plan($this->blog());
        self::assertTrue($plan->isEmpty());
        self::assertCount(2, $plan->warnings);

        $config = new Config(ignore: ['migrations', '/^tmp_/']);
        self::assertSame([], $this->plan($this->blog(), $config)->warnings);

        $prune = new Config(ignore: ['migrations'], undeclaredTables: UndeclaredPolicy::Prune);
        $plan  = $this->apply($this->blog(), $prune, allowDestructive: true);
        self::assertSame(['drop undeclared table tmp_import'], array_map(static fn ($s) => $s->description, $plan->steps));
        self::assertSame(['migrations', 'posts', 'users'], $this->tableNames());
    }

    public function testDeclaredTableDropAndRename(): void
    {
        $this->apply($this->blog());
        $this->connection->executeStatement('CREATE TABLE old_stuff (id INT NOT NULL, PRIMARY KEY (id))');
        $this->connection->executeStatement('CREATE TABLE clients (id INT NOT NULL, name VARCHAR(50) NOT NULL, PRIMARY KEY (id))');
        $this->insert('clients', [['id' => 1, 'name' => 'ACME']]);

        $database = $this->blogWith(static function (Database $s): void {
            $s->dropTable('old_stuff');
            $s->table('customers', static function (Table $t): void {
                $t->integer('id')->primary();
                $t->string('name', 50);
            })->renamedFrom('clients');
        });

        $plan = $this->apply($database, allowDestructive: true);

        self::assertSame(['rename table clients to customers', 'drop table old_stuff'], array_map(static fn ($s) => $s->description, $plan->steps));
        self::assertSame('ACME', $this->connection->fetchOne('SELECT name FROM customers'));
        self::assertSame(['customers', 'posts', 'users'], $this->tableNames());
        $this->assertConverged($database);
    }

    /** @param \Closure(Database): void $more */
    private function blogWith(\Closure $more): Database
    {
        $database = new Database(nullableByDefault: false);
        $database->table('users', static function (Table $t): void {
            $t->id();
            $t->string('email', 190)->unique();
            $t->string('name', 120);
            $t->string('status', 20)->default('active');
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
        $database->table('posts', static function (Table $t): void {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('title');
            $t->text('body')->nullable();
            $t->boolean('published')->default(false);
            $t->timestamps();
        });
        $more($database);
        $database->validate();

        return $database;
    }
}
