<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Unit;

use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlException;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlLoader;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DbmlLoaderTest extends TestCase
{
    private function load(string $dbml): Database
    {
        $database = new Database();
        (new DbmlLoader())->load($dbml, 'schema.dbml', $database);
        $database->validate();

        return $database;
    }

    public function testTypes(): void
    {
        $users = $this->load(<<<'DBML'
            Table t {
              a varchar(40)
              b varchar
              c char(2)
              d "bigint unsigned"
              e decimal(10, 2)
              f numeric
              g timestamptz
              h "timestamp with time zone"
              i uuid
              j jsonb
              k bytea
              l varbinary(16)
              m longtext
              n datetime_immutable
              o tinyint
              p string
              q string(20)
            }
            DBML)->getTable('t');

        self::assertNotNull($users);

        $summary = [];

        foreach ($users->columns() as $column) {
            $summary[$column->name] = trim(sprintf(
                '%s %s %s%s%s',
                $column->type,
                $column->length ?? '',
                $column->precision !== null ? $column->precision . ',' . $column->scale : '',
                $column->unsigned ? ' unsigned' : '',
                $column->fixed ? ' fixed' : '',
            ));
        }

        self::assertSame([
            'a' => 'string 40',
            'b' => 'string 255',
            'c' => 'string 2  fixed',
            'd' => 'bigint   unsigned',
            'e' => 'decimal  10,2',
            'f' => 'decimal  10,0',
            'g' => 'datetimetz_immutable',
            'h' => 'datetimetz_immutable',
            'i' => 'guid',
            'j' => 'json',
            'k' => 'blob',
            'l' => 'binary 16',
            'm' => 'text 4294967295',
            'n' => 'datetime_immutable',
            'o' => 'smallint',
            'p' => 'string',
            'q' => 'string 20',
        ], $summary);
    }

    public function testDefaultsAndNotes(): void
    {
        $table = $this->load(<<<'DBML'
            Table t {
              id int [pk, increment, note: 'Surrogate key']
              qty int [default: -3]
              ratio float [default: 1.5]
              label varchar(10) [default: 'it\'s']
              active boolean [default: true]
              created timestamp [default: `now()`]
              Note: '''
                Multi-line
                note
              '''
            }
            DBML)->getTable('t');

        self::assertNotNull($table);
        self::assertSame(-3, $table->getColumn('qty')?->default);
        self::assertSame(1.5, $table->getColumn('ratio')?->default);
        self::assertSame("it's", $table->getColumn('label')?->default);
        self::assertTrue($table->getColumn('active')?->default);
        self::assertTrue($table->getColumn('created')?->defaultIsCurrentTimestamp);
        self::assertSame('Surrogate key', $table->getColumn('id')?->comment);
        self::assertSame("Multi-line\nnote", $table->comment);
        self::assertSame(['id'], $table->primaryKey);
    }

    public function testCompositeKeysAndRefs(): void
    {
        $database = $this->load(<<<'DBML'
            Table merchants {
              id int
              country_code char(2)
              indexes { (id, country_code) [pk] }
            }
            Table merchant_periods {
              id int [pk]
              merchant_id int [not null]
              country_code char(2) [not null]
            }
            Ref merchant_periods_merchant_fk: merchant_periods.(merchant_id, country_code) > merchants.(id, country_code) [delete: set null, update: no action]
            Table owners {
              id int [pk]
              merchant_id int [ref: - merchants.id]
            }
            DBML);

        $foreignKey = $database->getTable('merchant_periods')?->foreignKeys[0];

        self::assertNotNull($foreignKey);
        self::assertSame('merchant_periods_merchant_fk', $foreignKey->name);
        self::assertSame(['merchant_id', 'country_code'], $foreignKey->columns);
        self::assertSame(['id', 'country_code'], $foreignKey->referencedColumns);
        self::assertSame('SET NULL', $foreignKey->onDelete);
        self::assertSame(['id', 'country_code'], $database->getTable('merchants')?->primaryKey);
        self::assertSame('merchants', $database->getTable('owners')?->foreignKeys[0]->referencedTable);
    }

    public function testOneToManyWrittenFromTheOneSide(): void
    {
        $database = $this->load(<<<'DBML'
            Table users {
              id int [pk]
            }
            Table posts {
              id int [pk]
              user_id int
            }
            Ref: users.id < posts.user_id
            DBML);

        self::assertSame('users', $database->getTable('posts')?->foreignKeys[0]->referencedTable);
        self::assertSame([], $database->getTable('users')?->foreignKeys);
    }

    public function testPartialsFollowDbmlPriority(): void
    {
        $table = $this->load(<<<'DBML'
            TablePartial a {
              id int [pk]
              code varchar(10)
            }
            TablePartial b {
              code varchar(20)
              created_at timestamp
            }
            Table t {
              ~a
              name varchar(50)
              ~b
              created_at datetime [not null]
            }
            DBML)->getTable('t');

        self::assertNotNull($table);
        self::assertSame(['id', 'code', 'name', 'created_at'], array_map(static fn ($c) => $c->name, $table->columns()));
        self::assertSame(20, $table->getColumn('code')?->length);
        self::assertFalse($table->getColumn('created_at')?->nullable);
    }

    public function testRenameHistoryGivesPreviousNames(): void
    {
        $table = $this->load(<<<'DBML'
            Table usuarios {
              criado_em timestamp
            }
            /* @ddm
            Table usuarios {
              history {
                created as clientes
                renamed to usuarios
              }
              column criado_em {
                created as craeted_at timestamp
                renamed to created_at
                renamed to criado_em
              }
            }
            */
            DBML)->getTable('usuarios');

        self::assertSame(['clientes'], $table?->previousNames);
        self::assertSame(['craeted_at', 'created_at'], $table?->getColumn('criado_em')?->previousNames);
        self::assertSame('created_at', $table?->getColumn('criado_em')?->renamedFrom);
    }

    /** @return iterable<string, array{string, string}> */
    public function testExplicitNullabilityRequiresNullOrNotNull(): void
    {
        $dbml = "Table t {\n  id int [pk]\n  a varchar(10) [not null]\n  b varchar(10) [null]\n  c varchar(10)\n}";

        try {
            (new DbmlLoader(explicitNullability: true))->load($dbml, 'schema.dbml', new Database());
            self::fail('Expected a DbmlException.');
        } catch (DbmlException $e) {
            self::assertStringContainsString('schema.dbml:5:3: Column c must say "null" or "not null"', $e->getMessage());
        }

        $database = new Database();
        (new DbmlLoader(explicitNullability: true))->load(str_replace('c varchar(10)', 'c varchar(10) [null]', $dbml), 'schema.dbml', $database);
        $table = $database->getTable('t');
        self::assertNotNull($table);
        self::assertSame([true, true, false, false], array_map(static fn ($c) => $c->isNotNull(), array_values($table->columns())));

        // Off by default: DBML's own rule, nullable unless "not null".
        $this->load($dbml);
    }

    public static function invalid(): iterable
    {
        yield 'unknown type' => ["Table t {\n  id int\n  x geometry\n}", 'schema.dbml:3:3: Unknown type "geometry"'];
        yield 'many to many' => ["Table a {\n  id int\n}\nTable b {\n  id int\n}\nRef: a.id <> b.id", 'schema.dbml:7:1: Many-to-many'];
        yield 'records' => ["Table t {\n  id int\n}\nrecords t(id) {\n  1\n}", 'schema.dbml:4:1: records blocks are not supported'];
        yield 'checks' => ["Table t {\n  id int\n  checks {\n    `id > 0`\n  }\n}", 'schema.dbml:3:3: checks blocks are not supported'];
        yield 'check setting' => ["Table t {\n  id int [check: `id > 0`]\n}", 'schema.dbml:2:11: check is not supported'];
        yield 'schema' => ["Table core.t {\n  id int\n}", 'Schema "core" is not supported'];
        yield 'expression index' => ["Table t {\n  id int\n  indexes {\n    (`id*2`)\n  }\n}", 'schema.dbml:4:5: Index on the expression'];
        yield 'hash index' => ["Table t {\n  id int\n  indexes {\n    id [type: hash]\n  }\n}", 'Index type "hash" is not supported'];
        yield 'fulltext outside ddm' => ["Table t {\n  id int\n  indexes {\n    id [type: fulltext]\n  }\n}", 'declare them in the @ddm block'];
        yield 'default expression' => ["Table t {\n  id int [default: `random()`]\n}", 'Default expression `random()` is not supported'];
        yield 'unclosed table' => ["Table t {\n  id int\n", 'Table t is not closed'];
        yield 'ddm inside table' => ["Table t {\n  id int\n  /* @ddm */\n}", '@ddm blocks go outside tables'];
        yield 'ddm unknown table' => ["Table t {\n  id int\n}\n/* @ddm\nTable u {\n}\n*/", '@ddm Table u has no Table u'];
        yield 'ddm unknown column' => ["Table t {\n  id int\n}\n/* @ddm\nTable t {\n  options { x [deprecated] }\n}\n*/", 'schema.dbml:6:13: options: table t has no column x'];
        yield 'ddm unknown option' => ["Table t {\n  id int\n}\n/* @ddm\nTable t {\n  options { id [nope] }\n}\n*/", 'Unknown option "nope"'];
        yield 'history must end on current name' => ["Table t {\n  id int\n}\n/* @ddm\nTable t {\n  history {\n    created as a\n    renamed to b\n  }\n}\n*/", 'the last name in its history is "b"'];
        yield 'callback not callable' => ["Table t {\n  id int\n}\n/* @ddm\nTable t {\n  options { id [backfill_callback: 'App\\Nope::x'] }\n}\n*/", 'backfill_callback "App\\Nope::x" is not callable'];
        yield 'split table without table' => ["Table t {\n  id int\n}\n/* @ddm\nSplitTable \"log_{year}\" [ensure_ahead: 1]\n*/", 'Split table "log_{year}" has no Table'];
        yield 'unknown evolve' => ["Table \"log_{year}\" {\n  id int\n}\n/* @ddm\nSplitTable \"log_{year}\" [evolve: 'sometimes']\n*/", 'Unknown evolve "sometimes"'];
        yield 'declared and dropped in life' => ["Table t {\n  id int\n}\n/* @ddm\nTable t {\n  column id {\n    created as id\n    dropped\n  }\n}\n*/", 'cannot be dropped'];
        yield 'ref to unknown table' => ["Table t {\n  id int\n}\nRef: x.id > t.id", 'table x is not declared'];
    }

    #[DataProvider('invalid')]
    public function testInvalidFilesPointToTheProblem(string $dbml, string $message): void
    {
        $this->expectException(DbmlException::class);
        $this->expectExceptionMessage($message);

        $this->load($dbml);
    }

    public function testVisualElementsAreIgnored(): void
    {
        $database = $this->load(<<<'DBML'
            Project app {
              database_type: 'PostgreSQL'
              Note: 'Docs'
            }
            Table t [headercolor: #24BAB1, owner: 'data-team'] {
              id int [pk, classification: 'internal']
            }
            TableGroup g [color: #fff] {
              t
            }
            Note sticky {
              'A sticky note'
            }
            records t(id) [example] {
              1
            }
            DBML);

        self::assertNotNull($database->getTable('t'));
    }
}
