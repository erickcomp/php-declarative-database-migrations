<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use ErickComp\DeclarativeDatabaseMigrations\Console\ApplyCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\ConfigFile;
use ErickComp\DeclarativeDatabaseMigrations\Console\HistoryCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\PatchesCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\PatchesMarkAppliedCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\PlanCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\SchemaFromDbCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\SplitTablesCreateCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\SplitTablesDropCommand;
use ErickComp\DeclarativeDatabaseMigrations\Console\SplitTablesListCommand;
use ErickComp\DeclarativeDatabaseMigrations\Dbml\DbmlException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Execution\StalePlan;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Tester\CommandTester;

final class CliTest extends IntegrationTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/ddm-cli-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/schema', 0o777, true);

        $GLOBALS['ddm_cli_test_connection'] = $this->connection;

        file_put_contents($this->dir . '/ddm.php', <<<'PHP'
            <?php
            return [
                'connection' => static fn () => $GLOBALS['ddm_cli_test_connection'],
                'paths'      => ['schema'],
            ];
            PHP);

        $this->writeSchema("\$t->id();\n\$t->string('name', 80);");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,schema/,schema/*/}*', GLOB_BRACE) ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        @rmdir($this->dir . '/schema');
        @rmdir($this->dir);
        unset($GLOBALS['ddm_cli_test_connection']);

        parent::tearDown();
    }

    private function writeSchema(string $columns): void
    {
        file_put_contents($this->dir . '/schema/tags.php', <<<PHP
            <?php
            use ErickComp\\DeclarativeDatabaseMigrations\\Definition\\{Database, Table};

            return static function (Database \$s): void {
                \$s->table('tags', static function (Table \$t): void {
                    {$columns}
                });
            };
            PHP);
    }

    /** @param array<string, mixed> $input */
    private function command(string $command, array $input): CommandTester
    {
        $application = new Application();
        $application->addCommands([
            new PlanCommand(), new ApplyCommand(), new HistoryCommand(), new SchemaFromDbCommand(),
            new PatchesCommand(), new PatchesMarkAppliedCommand(),
            new SplitTablesCreateCommand(), new SplitTablesDropCommand(), new SplitTablesListCommand(),
        ]);
        $application->setAutoExit(false);

        $tester = new CommandTester($application->find($command));
        $tester->execute(['--config' => $this->dir . '/ddm.php', ...$input], ['interactive' => false]);

        return $tester;
    }

    public function testCommandsWithAnInjectedConfigLoader(): void
    {
        $loads  = 0;
        $loader = function (InputInterface $input) use (&$loads): ConfigFile {
            $loads++;

            return ConfigFile::fromArray(['connection' => $this->connection, 'paths' => ['schema']], $this->dir, 'Test');
        };

        $application = new Application();
        $application->addCommands([new PlanCommand($loader, 'my-ddm'), new ApplyCommand($loader, 'my-ddm')]);
        $application->setAutoExit(false);

        $plan = new CommandTester($application->find('plan'));
        self::assertFalse($application->find('plan')->getDefinition()->hasOption('config'));

        $file = $this->dir . '/plan.json';
        $plan->execute(['--out' => $file], ['interactive' => false, 'capture_stderr_separately' => true]);
        self::assertSame(0, $plan->getStatusCode());
        self::assertStringContainsString('create table tags', $plan->getDisplay());
        self::assertStringContainsString('my-ddm apply ' . $file, $plan->getErrorOutput());

        $apply = new CommandTester($application->find('apply'));
        $apply->execute(['--force' => true], ['interactive' => false]);
        self::assertSame(0, $apply->getStatusCode(), $apply->getDisplay());
        self::assertContains('tags', $this->tableNames());
        self::assertSame(2, $loads);
    }

    public function testConfigFromArrayWithoutConnection(): void
    {
        $this->expectException(DefinitionException::class);
        $this->expectExceptionMessage('Adapter config has no "connection".');

        ConfigFile::fromArray(['paths' => ['schema']], $this->dir, 'Adapter config');
    }

    public function testPlanOutThenApplyTheFile(): void
    {
        $file = $this->dir . '/plan.json';

        $plan = $this->command('plan', ['--out' => $file]);
        self::assertSame(0, $plan->getStatusCode());
        self::assertStringContainsString('create table tags', $plan->getDisplay());
        self::assertFileExists($file);

        $json = json_decode((string) file_get_contents($file), true);
        self::assertSame('create table tags', $json['steps'][0]['description']);
        self::assertIsString($json['definition_hash']);

        $apply = $this->command('apply', ['plan' => $file]);
        self::assertSame(0, $apply->getStatusCode(), $apply->getDisplay());
        self::assertStringContainsString('still valid', $apply->getDisplay());
        self::assertContains('tags', $this->tableNames());

        $history = $this->command('history', []);
        self::assertStringContainsString('applied', $history->getDisplay());
        self::assertStringContainsString('saved', $history->getDisplay());
    }

    public function testSplitTableCommands(): void
    {
        file_put_contents($this->dir . '/schema/log.php', <<<'PHP'
            <?php
            use ErickComp\DeclarativeDatabaseMigrations\Definition\{Database, Table};

            return static function (Database $s): void {
                $s->splitTable('log', 'log_{year}', static function (Table $t): void {
                    $t->id();
                    $t->string('message', 200);
                })->ensureAhead(1);
            };
            PHP);

        $year = (int) date('Y');

        $dryRun = $this->command('split-tables:create', ['--dry-run' => true]);
        self::assertStringContainsString('would create table log_' . $year, $dryRun->getDisplay());
        self::assertNotContains('log_' . $year, $this->tableNames());

        $create = $this->command('split-tables:create', ['split-tables' => ['log'], '--ahead' => '2']);
        self::assertSame(0, $create->getStatusCode(), $create->getDisplay());
        self::assertStringContainsString('create table log_' . ($year + 2), $create->getDisplay());
        self::assertNotContains('tags', $this->tableNames(), 'split-tables:create creates nothing else.');

        $this->command('split-tables:create', ['--ahead' => '0']);
        (new \ErickComp\DeclarativeDatabaseMigrations\SplitTables\SplitTables($this->connection, (new \ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader())->load([$this->dir . '/schema'])))
            ->ensure('log', (string) ($year - 5));

        $list = $this->command('split-tables:list', []);
        self::assertStringContainsString('log (log_{year}, ensureAhead 1', $list->getDisplay());
        self::assertMatchesRegularExpression('/log_' . $year . '\s+current, matches the template/', $list->getDisplay());

        $refused = $this->command('split-tables:drop', ['split-table' => 'log', 'keys' => [(string) ($year - 5)]]);
        self::assertSame(1, $refused->getStatusCode());
        self::assertStringContainsString('use --force', $refused->getDisplay());
        self::assertContains('log_' . ($year - 5), $this->tableNames());

        $drop = $this->command('split-tables:drop', ['split-table' => 'log', '--before' => (string) $year, '--force' => true]);
        self::assertSame(0, $drop->getStatusCode(), $drop->getDisplay());
        self::assertStringContainsString('drop table log_' . ($year - 5) . ' (0 rows)', $drop->getDisplay());
        self::assertNotContains('log_' . ($year - 5), $this->tableNames());

        $history = $this->command('history', []);
        self::assertStringContainsString('split-tables:drop', $history->getDisplay());
        self::assertStringContainsString('split-tables:create', $history->getDisplay());
    }

    public function testApplyRefusesAStaleFile(): void
    {
        $file = $this->dir . '/plan.json';
        $this->command('plan', ['--out' => $file]);

        $this->writeSchema("\$t->id();\n\$t->string('name', 120);");

        $this->expectException(StalePlan::class);
        $this->command('apply', ['plan' => $file]);
    }

    public function testDataPatchesFromDatabasePatches(): void
    {
        $patches = $this->dir . '/database/patches';
        mkdir($patches, 0o777, true);

        $patch = static fn (string $name): string => <<<PHP
            <?php
            use Doctrine\\DBAL\\Connection;
            use ErickComp\\DeclarativeDatabaseMigrations\\Patch\\{DataPatch, PatchPhase};

            return new class extends DataPatch {
                public function phase(): PatchPhase { return PatchPhase::AfterSchema; }
                public function apply(Connection \$db): void { \$db->insert('tags', ['name' => '{$name}']); }
            };
            PHP;

        file_put_contents($patches . '/2026_12_11_seed_tags.php', $patch('seeded'));
        file_put_contents($patches . '/2026_12_12_done_by_hand.php', $patch('by hand'));

        try {
            $list = $this->command('patches', []);
            self::assertMatchesRegularExpression('/2026_12_11_seed_tags\s+\|\s+pending\s+\|\s+after schema/', $list->getDisplay());
            self::assertStringContainsString('2 pending: they run on the next apply.', $list->getDisplay());

            $mark = $this->command('patches:mark-applied', ['patches' => ['2026_12_12_done_by_hand']]);
            self::assertStringContainsString('2026_12_12_done_by_hand marked as applied', $mark->getDisplay());

            $plan = $this->command('plan', ['--exit-code' => true]);
            self::assertStringContainsString('[patch after schema] data patch 2026_12_11_seed_tags', $plan->getDisplay());
            self::assertStringNotContainsString('done_by_hand', $plan->getDisplay());

            self::assertSame(0, $this->command('apply', ['--force' => true])->getStatusCode());
            self::assertSame(['seeded'], $this->connection->fetchFirstColumn('SELECT name FROM tags'));
            self::assertSame(0, $this->command('plan', ['--exit-code' => true])->getStatusCode());

            $list = $this->command('patches', [])->getDisplay();
            self::assertMatchesRegularExpression('/2026_12_11_seed_tags\s+\|\s+applied\s+\|\s+after schema\s+\|[^|]+\|\s+#\d+/', $list);
            self::assertMatchesRegularExpression('/2026_12_12_done_by_hand\s+\|\s+marked/', $list);
            self::assertStringContainsString('No pending data patches.', $list);
        } finally {
            array_map('unlink', glob($patches . '/*.php') ?: []);
            @rmdir($patches);
            @rmdir($this->dir . '/database');
        }
    }

    public function testLiveApplyAndExitCode(): void
    {
        self::assertSame(PlanCommand::EXIT_CHANGES, $this->command('plan', ['--exit-code' => true])->getStatusCode());
        self::assertSame(0, $this->command('apply', ['--force' => true])->getStatusCode());
        self::assertSame(0, $this->command('plan', ['--exit-code' => true])->getStatusCode());
    }

    public function testSchemaFromDbWritesTheUndeclaredTablesAndASplitTable(): void
    {
        foreach (['log_2025', 'log_2026'] as $table) {
            $this->connection->executeStatement(sprintf('CREATE TABLE %s (id INTEGER NOT NULL PRIMARY KEY, message VARCHAR(200) NOT NULL)', $table));
        }

        $this->connection->executeStatement('CREATE TABLE notes (id INTEGER NOT NULL PRIMARY KEY, body VARCHAR(200) NULL)');

        $generate = $this->command('schema-from-db', []);

        self::assertSame(0, $generate->getStatusCode(), $generate->getDisplay());
        self::assertStringContainsString('suggested split table "log", pattern log_{year}', $generate->getDisplay());
        self::assertStringContainsString('shows no changes', $generate->getDisplay());
        self::assertFileExists($this->dir . '/schema/log.php');
        self::assertFileExists($this->dir . '/schema/notes.php');

        // tags is declared (not created yet): the plan only creates it.
        $plan = $this->command('plan', []);
        self::assertStringContainsString('create table tags', $plan->getDisplay());
        self::assertStringNotContainsString('notes', $plan->getDisplay());
        self::assertStringNotContainsString('log_', $plan->getDisplay());

        self::assertStringContainsString('Nothing to generate', $this->command('schema-from-db', [])->getDisplay());
    }

    public function testSchemaFromDbDoesNotOverwriteFilesWithoutForce(): void
    {
        $this->connection->executeStatement('CREATE TABLE notes (id INTEGER NOT NULL PRIMARY KEY, body VARCHAR(200) NULL)');
        file_put_contents($this->dir . '/schema/notes.php', "<?php\nreturn static function (\$s): void {};\n");

        $refused = $this->command('schema-from-db', []);
        self::assertSame(1, $refused->getStatusCode());
        self::assertStringContainsString('already exist', $refused->getDisplay());
        self::assertStringNotContainsString('table(', (string) file_get_contents($this->dir . '/schema/notes.php'));

        self::assertSame(0, $this->command('schema-from-db', ['--force' => true])->getStatusCode());
        self::assertStringContainsString("\$s->table('notes'", (string) file_get_contents($this->dir . '/schema/notes.php'));
    }

    public function testSchemaFromDbDryRunWritesNothing(): void
    {
        $this->connection->executeStatement('CREATE TABLE notes (id INTEGER NOT NULL PRIMARY KEY, body VARCHAR(200) NULL)');

        $generate = $this->command('schema-from-db', ['--dry-run' => true, '--tables' => 'notes']);

        self::assertStringContainsString("\$s->table('notes'", $generate->getDisplay());
        self::assertFileDoesNotExist($this->dir . '/schema/notes.php');
    }

    public function testApplyLeavesNamedDestructiveStepsPending(): void
    {
        $this->command('apply', ['--force' => true]);
        $this->writeSchema("\$t->id();\n\$t->dropColumn('name');");

        $apply = $this->command('apply', ['--force' => true, '--skip-destructive' => 'tags.name']);

        self::assertSame(0, $apply->getStatusCode(), $apply->getDisplay());
        self::assertStringContainsString('skipped (destructive, still pending): drop column tags.name', $apply->getDisplay());
        self::assertContains('name', $this->columnNames('tags'));

        $all = $this->command('apply', ['--force' => true, '--skip-destructive-all' => true]);
        self::assertSame(0, $all->getStatusCode(), $all->getDisplay());

        $this->expectException(\InvalidArgumentException::class);
        $this->command('apply', ['--force' => true, '--skip-destructive-all' => true, '--skip-destructive' => 'tags.name']);
    }

    public function testSchemaFromDbWritesOneDbmlFile(): void
    {
        $this->connection->executeStatement('CREATE TABLE notes (id INTEGER NOT NULL PRIMARY KEY, body VARCHAR(200) NULL)');

        $generate = $this->command('schema-from-db', ['--format' => 'dbml', '--out' => $this->dir . '/schema/app.dbml']);

        self::assertSame(0, $generate->getStatusCode(), $generate->getDisplay());
        self::assertStringContainsString('shows no changes', $generate->getDisplay());
        self::assertStringContainsString("Table notes {\n", (string) file_get_contents($this->dir . '/schema/app.dbml'));

        $plan = $this->command('plan', []);
        self::assertStringNotContainsString('notes', $plan->getDisplay());
    }

    public function testExplicitNullabilityFromTheConfigFile(): void
    {
        file_put_contents($this->dir . '/ddm.php', <<<'PHP'
            <?php
            return [
                'connection' => static fn () => $GLOBALS['ddm_cli_test_connection'],
                'paths'      => ['schema'],
                'dbml'       => ['explicit_nullability' => true],
            ];
            PHP);

        $this->connection->executeStatement('CREATE TABLE notes (id INTEGER NOT NULL PRIMARY KEY, body VARCHAR(200) NULL)');

        $generate = $this->command('schema-from-db', ['--format' => 'dbml', '--tables' => 'notes']);
        self::assertSame(0, $generate->getStatusCode(), $generate->getDisplay());
        self::assertStringContainsString('body varchar(200) [null]', (string) file_get_contents($this->dir . '/schema/schema.dbml'));

        file_put_contents($this->dir . '/schema/more.dbml', "Table more {\n  id int [pk]\n  memo text\n}\n");

        $this->expectException(DbmlException::class);
        $this->expectExceptionMessage('more.dbml:3:3: Column memo must say "null" or "not null"');
        $this->command('plan', []);
    }
}
