<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;

final class NullabilityTest extends IntegrationTestCase
{
    public function testColumnsAreNullableByDefaultUnlessTheySayNotNull(): void
    {
        $database = $this->define(static function (Database $s): void {
            $s->table('orders', static function (Table $t): void {
                $t->id();
                $t->string('code', 20)->notNull();
                $t->string('note', 200);
                $t->foreignId('customer_id');
            });

            $s->table('order_tags', static function (Table $t): void {
                $t->string('tenant', 20);
                $t->string('tag', 30);
                $t->primary(['tenant', 'tag']);
            });
        }, nullableByDefault: true);

        $notNull = static fn (string $table): array => array_map(
            static fn ($c): bool => $c->isNotNull(),
            array_column(array_map(static fn ($c) => [$c->name, $c], (array) $database->getTable($table)?->columns()), 1, 0),
        );

        self::assertSame(['id' => true, 'code' => true, 'note' => false, 'customer_id' => false], $notNull('orders'));
        self::assertSame(['tenant' => true, 'tag' => true], $notNull('order_tags'), 'primary key columns are NOT NULL');

        $this->apply($database);
        $this->assertConverged($database);
    }

    public function testLaravelRuleWhenTurnedOff(): void
    {
        $database = $this->define(static function (Database $s): void {
            $s->table('orders', static function (Table $t): void {
                $t->id();
                $t->string('code', 20);
                $t->string('note', 200)->nullable();
            });
        });

        $columns = $database->getTable('orders')?->columns() ?? [];
        self::assertSame([true, true, false], array_map(static fn ($c): bool => $c->isNotNull(), array_values($columns)));
    }

    public function testConfigKey(): void
    {
        self::assertTrue((new Config())->nullableByDefault);
        self::assertTrue(Config::fromArray([])->nullableByDefault);
        self::assertFalse(Config::fromArray(['php' => ['nullable_by_default' => false]])->nullableByDefault);
    }

    public function testBackfillOnANullableColumnIsAnError(): void
    {
        $this->expectException(\ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException::class);
        $this->expectExceptionMessage('Column "orders.code" has a backfill but accepts NULL; add notNull()');

        $this->define(static function (Database $s): void {
            $s->table('orders', static function (Table $t): void {
                $t->id();
                $t->string('code', 20)->backfill('x');
            });
        }, nullableByDefault: true);
    }
}
