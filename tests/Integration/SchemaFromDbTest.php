<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use DateTimeImmutable;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Index;
use Doctrine\DBAL\Schema\Index\IndexType;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table as DbalTable;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Generation\DefinitionGenerator;
use ErickComp\DeclarativeDatabaseMigrations\Generation\GenerationOptions;
use ErickComp\DeclarativeDatabaseMigrations\Generation\GenerationResult;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;

final class SchemaFromDbTest extends IntegrationTestCase
{
    private DateTimeImmutable $now;
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = new DateTimeImmutable('2026-12-09 10:00:00');
        $this->dir = sys_get_temp_dir() . '/ddm-schema-from-db-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*.{php,dbml}', GLOB_BRACE) ?: [] as $file) {
            unlink($file);
        }

        @rmdir($this->dir);

        parent::tearDown();
    }

    public function testTablesCreatedByHandWrittenSqlGiveAnEmptyPlan(): void
    {
        foreach ($this->legacySchema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $result = $this->generateAndCheck(config: new Config(nullableByDefault: false));
        $users  = $result->files['users.php'];
        $posts  = $result->files['posts.php'];

        self::assertStringContainsString("\$s->table('users', static function (Table \$t): void {", $users);
        self::assertStringContainsString("\$t->string('email', 190)", $users);
        self::assertStringContainsString("->unique();", $users);
        self::assertStringContainsString("\$t->string('status', 20)->default('active')", $users);
        self::assertStringContainsString("\$t->index('status', 'idx_users_status');", $users);
        self::assertStringContainsString("\$t->timestamps();", $users);
        self::assertStringContainsString("->constrained()->cascadeOnDelete()", $posts);
        self::assertStringContainsString("\$t->index(['user_id', 'published_at']);", $posts);
        self::assertSame(['posts.php', 'users.php'], array_keys($result->files));
    }

    public function testNullableByDefaultWritesNotNullInstead(): void
    {
        foreach ($this->legacySchema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $users = $this->generateAndCheck()->files['users.php'];

        self::assertStringContainsString('// Columns accept NULL unless they say notNull()', $users);
        self::assertStringContainsString("\$t->string('status', 20)->notNull()->default('active')", $users);
        self::assertStringNotContainsString('->nullable()', $users);
    }

    public function testSplitTableIsSuggestedAndOldInstancesThatDifferAreFrozen(): void
    {
        $this->createLog('log_2024', withContext: false);
        $this->createLog('log_2025');
        $this->createLog('log_2026');

        $result = $this->generateAndCheck();
        $code   = $result->files['log.php'];

        self::assertSame(['log.php'], array_keys($result->files));
        self::assertSame(['log_2024', 'log_2025', 'log_2026'], $result->contents['log.php']);
        self::assertStringContainsString("\$s->splitTable('log', 'log_{year}', static function (Table \$t): void {", $code);
        self::assertStringContainsString("\$t->index(['level', 'created_at']);", $code);
        self::assertStringContainsString('->ensureAhead(0) // log_2027 does not exist yet', $code);
        self::assertStringContainsString("->freeze(['2024']);", $code);
        self::assertStringContainsString('log_2024 differs from the template (missing column: context)', $code);

        $splitTable = $result->database->splitTables()[0];
        self::assertTrue($splitTable->isFrozen('2024'));
        self::assertFalse($splitTable->isFrozen('2025'));
    }

    public function testEnsureAheadCoversTheTablesThatAlreadyExist(): void
    {
        $this->createLog('log_2026');
        $this->createLog('log_2027');

        $code = $this->generateAndCheck()->files['log.php'];

        self::assertStringContainsString('->ensureAhead(1);', $code);
        self::assertStringNotContainsString('freeze', $code);
    }

    public function testTablesWithANumberButDifferentStructuresAreNotGrouped(): void
    {
        $this->createLog('log_2026');
        $this->connection->createSchemaManager()->createTable(
            DbalTable::editor()
                ->setUnquotedName('report_2025')
                ->setColumns(Column::editor()->setUnquotedName('code')->setTypeName('string')->setLength(10)->create())
                ->create(),
        );
        $this->connection->createSchemaManager()->createTable(
            DbalTable::editor()
                ->setUnquotedName('report_2026')
                ->setColumns(Column::editor()->setUnquotedName('total')->setTypeName('integer')->create())
                ->create(),
        );

        $result = $this->generateAndCheck();

        self::assertSame(['log_2026.php', 'report_2025.php', 'report_2026.php'], array_keys($result->files));
        self::assertStringContainsString('too different', implode("\n", $result->notices));
    }

    public function testASplitTablePatternCanBeGiven(): void
    {
        $this->createLog('log_2026');

        $result = $this->generateAndCheck(new GenerationOptions(splitTables: ['log_{year}']));

        self::assertSame(['log.php'], array_keys($result->files));
        self::assertStringContainsString("'log_{year}'", $result->files['log.php']);
    }

    public function testSplitTablesCanBeTurnedOff(): void
    {
        $this->createLog('log_2025');
        $this->createLog('log_2026');

        $result = $this->generateAndCheck(new GenerationOptions(guessSplitTables: false));

        self::assertSame(['log_2025.php', 'log_2026.php'], array_keys($result->files));
    }

    public function testIgnoredAndDeclaredTablesAreLeftOut(): void
    {
        foreach ($this->legacySchema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $this->createLog('migrations');

        $declared = $this->define(static function (Database $s): void {
            $s->table('users', static function (Table $t): void {
                $t->id();
            });
        });

        $result = (new DefinitionGenerator($this->connection, new Config(ignore: ['migrations'])))->generate($declared, now: $this->now);

        self::assertSame(['posts.php'], array_keys($result->files));
        self::assertSame(['users'], $result->skipped);
    }

    public function testIgnoredColumnsAreLeftOut(): void
    {
        foreach ($this->legacySchema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $config = new Config(ignore: ['users.status']);
        $result = $this->generateAndCheck(config: $config);

        self::assertStringNotContainsString("'status'", $result->files['users.php']);
    }

    public function testDbmlFromHandWrittenSqlGivesAnEmptyPlan(): void
    {
        foreach ($this->legacySchema() as $sql) {
            $this->connection->executeStatement($sql);
        }

        $result = $this->generateAndCheck(new GenerationOptions(format: GenerationOptions::DBML));
        $dbml   = $result->files['schema.dbml'];

        self::assertSame(['schema.dbml'], array_keys($result->files));
        self::assertStringContainsString("Table users {\n", $dbml);
        self::assertStringContainsString('email varchar(190) [not null, unique]', $dbml);
        self::assertStringContainsString("status varchar(20) [not null, default: 'active']", $dbml);
        self::assertStringContainsString("(status) [name: 'idx_users_status']", $dbml);
        self::assertStringContainsString('Ref: posts.user_id > users.id [delete: cascade', $dbml);

        if ($this->platformIs('mysql')) {
            self::assertStringContainsString("\n/* @ddm\n", $dbml);
            self::assertStringContainsString("Table users {\n  platform mysql [engine: 'InnoDB'", $dbml);
        }
    }

    public function testDbmlSplitTableUsesThePatternAsTheTemplateName(): void
    {
        $this->createLog('log_2024', withContext: false);
        $this->createLog('log_2025');
        $this->createLog('log_2026');

        $result = $this->generateAndCheck(new GenerationOptions(format: GenerationOptions::DBML, dbmlFile: 'logs.dbml'));
        $dbml   = $result->files['logs.dbml'];

        self::assertStringContainsString('Table "log_{year}" {', $dbml);
        self::assertStringContainsString("SplitTable \"log_{year}\" [ensure_ahead: 0, freeze: '2024']", $dbml);
        self::assertStringContainsString('// log_2024 differs from the template', $dbml);
        self::assertStringContainsString('suggested split table "log", pattern log_{year}', implode("\n", $result->summary($this->dir)));
    }

    private function generateAndCheck(GenerationOptions $options = new GenerationOptions(), ?Config $config = null): GenerationResult
    {
        $config ??= new Config();
        $result   = (new DefinitionGenerator($this->connection, $config))->generate(null, $options, $this->now);

        self::assertSame([], $result->differences, "The generated files do not reproduce the database:\n" . implode("\n", $result->differences));

        foreach ($result->files as $file => $code) {
            file_put_contents($this->dir . '/' . $file, $code);
        }

        // What `ddm plan` would do with the written files.
        $plan = $this->plan(DefinitionLoader::for($config)->load([$this->dir]), $config, $this->now);

        self::assertTrue($plan->isEmpty(), "Expected an empty plan right after generating, got:\n" . $plan->toText() . "\n\n" . implode("\n\n", $result->files));

        return $result;
    }

    private function createLog(string $name, bool $withContext = true): void
    {
        $columns = [
            Column::editor()->setUnquotedName('id')->setTypeName('bigint')->setUnsigned(true)->setAutoincrement(true)->create(),
            Column::editor()->setUnquotedName('level')->setTypeName('string')->setLength(10)->create(),
            Column::editor()->setUnquotedName('message')->setTypeName('text')->create(),
        ];

        if ($withContext) {
            $columns[] = Column::editor()->setUnquotedName('context')->setTypeName('json')->setNotNull(false)->create();
        }

        $columns[] = Column::editor()->setUnquotedName('created_at')->setTypeName('datetime_immutable')->create();

        $this->connection->createSchemaManager()->createTable(
            DbalTable::editor()
                ->setUnquotedName($name)
                ->setColumns(...$columns)
                ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setUnquotedColumnNames('id')->create())
                ->setIndexes(
                    Index::editor()
                        ->setUnquotedName($name . '_level_created_at_index')
                        ->setUnquotedColumnNames('level', 'created_at')
                        ->setType(IndexType::REGULAR)
                        ->create(),
                )
                ->create(),
        );
    }

    /**
     * The kind of SQL a project that used plain migrations has run: written by hand, per database.
     *
     * @return list<string>
     */
    private function legacySchema(): array
    {
        return match (true) {
            $this->platformIs('mysql') => [
                'CREATE TABLE users (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    email VARCHAR(190) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT \'active\',
                    is_vip TINYINT(1) NOT NULL DEFAULT 0,
                    balance DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
                    code CHAR(8) NULL,
                    notes TEXT NULL,
                    visits INT NOT NULL DEFAULT 0,
                    email_verified_at TIMESTAMP NULL,
                    seen_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    created_at DATETIME NULL,
                    updated_at DATETIME NULL,
                    UNIQUE KEY users_email_unique (email),
                    KEY idx_users_status (status)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
                'CREATE TABLE posts (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                    user_id BIGINT UNSIGNED NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    body LONGTEXT NULL,
                    published_at DATETIME NULL,
                    KEY posts_user_id_published_at_index (user_id, published_at),
                    CONSTRAINT posts_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci',
            ],
            $this->platformIs('postgresql') => [
                'CREATE TABLE users (
                    id BIGSERIAL PRIMARY KEY,
                    email VARCHAR(190) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT \'active\',
                    is_vip BOOLEAN NOT NULL DEFAULT false,
                    balance DECIMAL(10, 2) NOT NULL DEFAULT 0,
                    code CHAR(8) NULL,
                    notes TEXT NULL,
                    visits INTEGER NOT NULL DEFAULT 0,
                    created_at TIMESTAMP(0) WITHOUT TIME ZONE NULL,
                    updated_at TIMESTAMP(0) WITHOUT TIME ZONE NULL
                )',
                'CREATE UNIQUE INDEX users_email_unique ON users (email)',
                'CREATE INDEX idx_users_status ON users (status)',
                'CREATE TABLE posts (
                    id BIGSERIAL PRIMARY KEY,
                    user_id BIGINT NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    body TEXT NULL,
                    published_at TIMESTAMP(0) WITHOUT TIME ZONE NULL,
                    CONSTRAINT posts_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )',
                'CREATE INDEX posts_user_id_published_at_index ON posts (user_id, published_at)',
            ],
            $this->platformIs('sqlserver') => [
                'CREATE TABLE users (
                    id BIGINT IDENTITY(1,1) NOT NULL PRIMARY KEY,
                    email NVARCHAR(190) NOT NULL,
                    name NVARCHAR(120) NOT NULL,
                    status NVARCHAR(20) NOT NULL DEFAULT \'active\',
                    is_vip BIT NOT NULL DEFAULT 0,
                    balance DECIMAL(10, 2) NOT NULL DEFAULT 0,
                    code NCHAR(8) NULL,
                    notes NVARCHAR(MAX) NULL,
                    visits INT NOT NULL DEFAULT 0,
                    created_at DATETIME2(6) NULL,
                    updated_at DATETIME2(6) NULL
                )',
                'CREATE UNIQUE INDEX users_email_unique ON users (email)',
                'CREATE INDEX idx_users_status ON users (status)',
                'CREATE TABLE posts (
                    id BIGINT IDENTITY(1,1) NOT NULL PRIMARY KEY,
                    user_id BIGINT NOT NULL,
                    title NVARCHAR(255) NOT NULL,
                    body NVARCHAR(MAX) NULL,
                    published_at DATETIME2(6) NULL,
                    CONSTRAINT posts_user_id_foreign FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )',
                'CREATE INDEX posts_user_id_published_at_index ON posts (user_id, published_at)',
            ],
            default => [
                'CREATE TABLE users (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    email VARCHAR(190) NOT NULL,
                    name VARCHAR(120) NOT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT \'active\',
                    is_vip BOOLEAN NOT NULL DEFAULT 0,
                    balance NUMERIC(10, 2) NOT NULL DEFAULT 0,
                    code CHAR(8) NULL,
                    notes TEXT NULL,
                    visits INTEGER NOT NULL DEFAULT 0,
                    created_at DATETIME NULL,
                    updated_at DATETIME NULL
                )',
                'CREATE UNIQUE INDEX users_email_unique ON users (email)',
                'CREATE INDEX idx_users_status ON users (status)',
                'CREATE TABLE posts (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    user_id INTEGER NOT NULL,
                    title VARCHAR(255) NOT NULL,
                    body TEXT NULL,
                    published_at DATETIME NULL,
                    FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
                )',
                'CREATE INDEX posts_user_id_published_at_index ON posts (user_id, published_at)',
            ],
        };
    }
}
