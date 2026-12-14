<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use DateTimeImmutable;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlLoader;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Generation\DbmlWriter;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Phase;
use ErickComp\DeclarativeDatabaseMigrations\Plan\PlanningException;

final class DbmlTest extends IntegrationTestCase
{
    private const string BLOG = <<<'DBML'
        Project blog { database_type: 'MySQL' }

        enum post_status {
          draft
          published [note: 'visible to everyone']
        }

        TablePartial timestamps {
          created_at timestamp
          updated_at timestamp
        }

        Table users as U [headercolor: #3498DB, note: 'People who write'] {
          id "bigint unsigned" [pk, increment]
          email varchar(190) [not null, unique]
          name varchar(120) [not null]
          status varchar(20) [not null, default: 'active']
          score int [not null, default: 0]
          ~timestamps

          indexes {
            (status, created_at)
          }
        }

        Table posts {
          id "bigint unsigned" [pk, increment]
          user_id "bigint unsigned" [not null]
          title varchar [not null]
          body text
          status post_status [not null, default: 'draft']
          price decimal(10, 2)
          published boolean [not null, default: false]
          ~timestamps
        }

        Ref: posts.user_id > U.id [delete: cascade]
        DBML;

    private function load(string $dbml, ?Database $into = null): Database
    {
        $database = $into ?? new Database();
        (new DbmlLoader())->load($dbml, 'schema.dbml', $database);
        $database->validate();

        return $database;
    }

    /** The same blog written with the PHP API. */
    private function blogInPhp(): Database
    {
        return $this->define(static function (Database $s): void {
            $s->table('users', static function (Table $t): void {
                $t->id();
                $t->string('email', 190)->unique();
                $t->string('name', 120);
                $t->string('status', 20)->default('active');
                $t->integer('score')->default(0);
                $t->timestamps();
                $t->index(['status', 'created_at']);
                $t->comment('People who write');
            });

            $s->table('posts', static function (Table $t): void {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('title');
                $t->text('body')->nullable();
                $t->column('status', 'enum')->values(['draft', 'published'])->default('draft');
                $t->decimal('price', 10, 2)->nullable();
                $t->boolean('published')->default(false);
                $t->timestamps();
            });
        });
    }

    public function testDbmlPlansLikeTheSamePhpDefinition(): void
    {
        $dbml = $this->plan($this->load(self::BLOG));
        $php  = $this->plan($this->blogInPhp());

        self::assertSame($php->toSql(), $dbml->toSql());

        $this->apply($this->load(self::BLOG));
        $this->assertConverged($this->load(self::BLOG));
        $this->assertConverged($this->blogInPhp());
    }

    public function testColumnsAreNullableUnlessNotNull(): void
    {
        $database = $this->load(self::BLOG);
        $posts    = $database->getTable('posts');

        self::assertNotNull($posts);
        self::assertTrue($posts->getColumn('body')?->nullable);
        self::assertFalse($posts->getColumn('title')?->nullable);
        self::assertFalse($posts->getColumn('id')?->nullable);
    }

    public function testRenameChainConvergesFromAnyPreviousName(): void
    {
        $old = <<<'DBML'
            Table clientes {
              id int [pk, increment]
              craeted_at timestamp
            }
            DBML;

        $this->apply($this->load($old));
        $this->insert('clientes', [['craeted_at' => '2024-02-01 10:00:00']]);

        $current = <<<'DBML'
            Table usuarios {
              id int [pk, increment]
              criado_em timestamp
            }

            /* @ddm
            Table usuarios {
              history {
                created as clientes [at: '2024-02-01']
                renamed to usuarios [at: '2025-01-10']
              }
              column criado_em {
                created as craeted_at timestamp [at: '2024-02-01']
                renamed to created_at [at: '2026-03-01', note: 'typo']
                type changed from datetime [at: '2026-05-02']
                renamed to criado_em [at: '2026-11-10']
              }
            }
            */
            DBML;

        $plan = $this->apply($this->load($current));

        self::assertSame(
            ['rename table clientes to usuarios', 'rename column usuarios.craeted_at to criado_em'],
            array_map(static fn ($s) => $s->description, $plan->steps),
        );
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM usuarios WHERE criado_em IS NOT NULL'));
        $this->assertConverged($this->load($current));
    }

    public function testRenameFailsWhenTwoPreviousNamesExist(): void
    {
        $this->apply($this->load("Table t {\n  id int [pk]\n  a int\n  b int\n}"));

        $this->expectException(PlanningException::class);
        $this->expectExceptionMessage('several previous names');

        $this->plan($this->load(<<<'DBML'
            Table t {
              id int [pk]
              c int
            }
            /* @ddm
            Table t {
              column c {
                created as a
                renamed to b
                renamed to c
              }
            }
            */
            DBML));
    }

    public function testDroppedHistoryRemovesWhatStillExists(): void
    {
        $this->apply($this->load(<<<'DBML'
            Table usuarios {
              id int [pk, increment]
              senha_md5 varchar(32)
            }
            Table produtos {
              id int [pk, increment]
            }
            DBML));

        $current = <<<'DBML'
            Table usuarios {
              id int [pk, increment]
            }

            /* @ddm
            Table usuarios {
              dropped {
                column senha_md5 varchar(32) {
                  created as senha varchar(32) [at: '2024-02-01']
                  renamed to senha_md5 [at: '2025-06-01']
                  dropped [at: '2026-11-20', note: 'bcrypt']
                }
              }
            }

            dropped Table produtos {
              id int [pk, increment]
              history {
                created as produtos [at: '2023-05-01']
                dropped [at: '2026-12-10']
              }
            }

            dropped Table comandas {
              history {
                dropped [at: '2026-12-10']
              }
            }
            */
            DBML;

        $plan = $this->plan($this->load($current));

        self::assertSame(
            ['alter table usuarios: drop column senha_md5', 'drop table produtos'],
            array_map(static fn ($s) => $s->description, $plan->steps),
        );
        self::assertTrue($plan->steps[0]->destructive);

        $this->apply($this->load($current), allowDestructive: true);
        $this->assertConverged($this->load($current));
    }

    public function testDeclarationWinsOverDroppedHistory(): void
    {
        $dbml = <<<'DBML'
            Table produtos {
              id int [pk, increment]
              nome varchar(100)
            }
            /* @ddm
            Table produtos {
              dropped {
                column nome { dropped [at: '2025-01-01'] }
              }
            }
            dropped Table produtos [at: '2025-01-01']
            */
            DBML;

        $plan = $this->apply($this->load($dbml));

        self::assertSame(['create table produtos'], array_map(static fn ($s) => $s->description, $plan->steps));
        self::assertStringContainsString('Table produtos is recorded as dropped but is declared again', implode("\n", $plan->notices));
        self::assertStringContainsString('Column produtos.nome is recorded as dropped but is declared again', implode("\n", $plan->notices));
    }

    public function testIgnoreWinsOverDroppedHistory(): void
    {
        $this->apply($this->load("Table produtos {\n  id int [pk]\n}"));

        $plan = $this->plan($this->load("Table outra {\n  id int [pk]\n}\n/* @ddm\ndropped Table produtos\n*/"), new Config(ignore: ['produtos']));

        self::assertSame(['create table outra'], array_map(static fn ($s) => $s->description, $plan->steps));
    }

    public function testOptionsBackfillAndDeprecate(): void
    {
        $this->apply($this->load("Table users {\n  id int [pk, increment]\n  email varchar(190) [not null]\n  legacy varchar(30) [not null]\n}"));
        $this->insert('users', [['email' => 'Ana@Example.com', 'legacy' => 'x']]);

        $dbml = <<<'DBML'
            Table users {
              id int [pk, increment]
              email varchar(190) [not null]
              legacy varchar(30)
              is_vip boolean [not null]
              email_normalized varchar(190) [not null]
            }
            /* @ddm
            Table users {
              options {
                is_vip [backfill: false]
                email_normalized [backfill: `LOWER(email)`, backfill_batch: 100]
                legacy [deprecated]
              }
            }
            */
            DBML;

        $plan = $this->apply($this->load($dbml));

        self::assertContains(Phase::Backfill, array_map(static fn ($s) => $s->phase, $plan->steps));
        self::assertSame('ana@example.com', $this->connection->fetchOne('SELECT email_normalized FROM users'));
        self::assertTrue($this->load($dbml)->getTable('users')?->getColumn('legacy')?->deprecated);
        $this->assertConverged($this->load($dbml));
    }

    public function testBackfillCallback(): void
    {
        $this->apply($this->load("Table users {\n  id int [pk, increment]\n  email varchar(190) [not null]\n}"));
        $this->insert('users', [['email' => 'ana@example.com']]);

        $dbml = sprintf(<<<'DBML'
            Table users {
              id int [pk, increment]
              email varchar(190) [not null]
              domain varchar(190) [not null]
            }
            /* @ddm
            Table users {
              options { domain [backfill_callback: '%s::domain'] }
            }
            */
            DBML, DbmlBackfills::class);

        $this->apply($this->load($dbml));

        self::assertSame('example.com', $this->connection->fetchOne('SELECT domain FROM users'));
    }

    public function testSplitTableTemplateNamedByItsPattern(): void
    {
        $dbml = <<<'DBML'
            Table users {
              id int [pk, increment]
            }

            Table "log_{year}" [note: 'One table per year'] {
              id int [pk, increment]
              user_id int [ref: > users.id]
              level varchar(10) [not null]
              created_at datetime [not null]
              indexes { (level, created_at) }
            }

            /* @ddm
            SplitTable "log_{year}" [ensure_ahead: 1, evolve: 'since 2026', freeze: '2019, 2020']
            */
            DBML;

        $now      = new DateTimeImmutable('2026-12-09');
        $database = $this->load($dbml);
        $splitTable   = $database->splitTables()[0];

        self::assertSame('log', $splitTable->name);
        self::assertTrue($splitTable->isFrozen('2019'));
        self::assertNull($database->getTable('log_{year}'));

        $plan = $this->apply($database, now: $now);

        self::assertSame(
            ['create table users', 'create table log_2026', 'create table log_2027'],
            array_map(static fn ($s) => $s->description, $plan->steps),
        );
        $this->assertConverged($this->load($dbml), now: $now);
    }

    public function testFulltextAndPlatformOptionsInTheDdmBlock(): void
    {
        $database = $this->load(<<<'DBML'
            Table posts {
              id int [pk, increment]
              title varchar(200) [not null]
              body text
            }
            /* @ddm
            Table posts {
              indexes { (title, body) [fulltext, name: 'posts_search_fulltext'] }
              platform mysql [engine: 'InnoDB', charset: 'utf8mb4', collation: 'utf8mb4_unicode_ci']
              options { title [collation: 'utf8mb4_bin', charset: 'utf8mb4'] }
            }
            */
            DBML);

        $posts = $database->getTable('posts');

        self::assertNotNull($posts);
        self::assertSame('posts_search_fulltext', $posts->indexes[0]->name);
        self::assertSame(['engine' => 'InnoDB', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci'], $posts->platformOptions['mysql']);
        self::assertSame('utf8mb4_bin', $posts->getColumn('title')?->collation);
    }

    public function testWrittenDbmlPlansLikeTheDefinitionItCameFrom(): void
    {
        $php = $this->define(static function (Database $s): void {
            $s->table('accounts', static function (Table $t): void {
                $t->string('tenant', 20);
                $t->integer('number')->unsigned();
                $t->decimal('balance', 12, 4)->default('0.0000');
                $t->text('memo')->nullable()->comment("It's a note");
                $t->column('kind', 'enum')->values(['personal', 'business'])->default('personal');
                $t->primary(['tenant', 'number']);
                $t->unique(['tenant', 'balance'], 'accounts_tenant_balance_uq');
                $t->comment('Accounts by tenant');
            });

            $s->table('entries', static function (Table $t): void {
                $t->id();
                $t->string('tenant', 20);
                $t->integer('account_number')->unsigned();
                $t->dateTime('booked_at')->useCurrent();
                $t->foreign(['tenant', 'account_number'], 'entries_account_fk')->references(['tenant', 'number'])->on('accounts')->onDelete('cascade')->onUpdate('restrict');
            });

            $s->splitTable('audit', 'audit_{yearmonth}', static function (Table $t): void {
                $t->id();
                $t->string('action', 30);
                $t->index('action', '{table}_action_idx');
            })->ensureAhead(1)->freeze(['202401']);
        });

        $now      = new DateTimeImmutable('2026-12-09');
        $dbml     = (new DbmlWriter())->write($php);
        $fromDbml = $this->load($dbml);

        self::assertSame($this->plan($php, now: $now)->toSql(), $this->plan($fromDbml, now: $now)->toSql(), $dbml);
        self::assertSame($dbml, (new DbmlWriter())->write($fromDbml));

        $this->apply($fromDbml, now: $now);
        $this->assertConverged($php, now: $now);
    }

    public function testExplicitNullabilityWriterRoundTrip(): void
    {
        $php = $this->define(static function (Database $s): void {
            $s->table('notes', static function (Table $t): void {
                $t->id();
                $t->string('title', 80);
                $t->text('body')->nullable();
            });
        });

        $dbml = (new DbmlWriter(explicitNullability: true))->write($php);

        self::assertStringContainsString('title varchar(80) [not null]', $dbml);
        self::assertStringContainsString('body text [null]', $dbml);

        $database = new Database();
        (new DbmlLoader(explicitNullability: true))->load($dbml, 'schema.dbml', $database);
        self::assertSame($this->plan($php)->toSql(), $this->plan($database)->toSql());
    }

    public function testPlanSaysWhenAColumnBecomesNullable(): void
    {
        $this->apply($this->load("Table notes {\n  id int [pk]\n  title varchar(80) [not null]\n}"));

        $plan = $this->plan($this->load("Table notes {\n  id int [pk]\n  title varchar(80)\n}"));

        self::assertSame(['alter table notes: modify column title (now nullable)'], array_map(static fn ($s) => $s->description, $plan->steps));
    }

    public function testDbmlAndPhpFilesLoadTogether(): void
    {
        $dir = sys_get_temp_dir() . '/ddm-dbml-' . bin2hex(random_bytes(4));
        mkdir($dir);

        try {
            file_put_contents($dir . '/01_schema.dbml', "Table users {\n  id int [pk, increment]\n  email varchar(190) [not null]\n}\n");
            file_put_contents($dir . '/02_module.dbml', "Table users {\n  nickname varchar(50)\n}\n/* @ddm\nTable users [extend] {\n  options { nickname [collation: 'C'] }\n}\n*/\n");
            file_put_contents($dir . '/03_extra.php', <<<'PHP'
                <?php
                use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
                use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
                return static function (Database $s): void {
                    $s->extend('users', static fn (Table $t) => $t->string('bio', 200)->nullable());
                };
                PHP);

            $loader   = new DefinitionLoader();
            $database = $loader->load([$dir]);

            self::assertSame(['id', 'email', 'nickname', 'bio'], array_map(static fn ($c) => $c->name, $database->getTable('users')?->columns() ?? []));
            self::assertNotSame($loader->fingerprint([$dir]), hash('sha256', ''));
        } finally {
            array_map(unlink(...), glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }
}

/** Used by {@see DbmlTest::testBackfillCallback()}. */
final class DbmlBackfills
{
    /** @param array<string, mixed> $row */
    public static function domain(array $row): string
    {
        return substr((string) $row['email'], strpos((string) $row['email'], '@') + 1);
    }
}
