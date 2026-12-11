<?php

declare(strict_types=1);

namespace ErickComp\DeclarativeDatabaseMigrations\Tests\Integration;

use Closure;
use Doctrine\DBAL\Connection;
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Database;
use ErickComp\DeclarativeDatabaseMigrations\Definition\DefinitionException;
use ErickComp\DeclarativeDatabaseMigrations\Definition\Table;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Execution\StalePlan;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Patch\AppliedPatch;
use ErickComp\DeclarativeDatabaseMigrations\Patch\DataPatch;
use ErickComp\DeclarativeDatabaseMigrations\Patch\PatchPhase;
use ErickComp\DeclarativeDatabaseMigrations\Patch\PatchStatus;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Phase;
use ErickComp\DeclarativeDatabaseMigrations\Plan\PlanningException;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Step;
use RuntimeException;

final class DataPatchTest extends IntegrationTestCase
{
    /** @var list<string> ids of the patches that ran, in order */
    public static array $ran = [];

    protected function setUp(): void
    {
        parent::setUp();

        self::$ran = [];
    }

    /**
     * @param (Closure(Connection): void)|null $apply
     * @param list<string>                     $dependencies
     */
    private static function patch(string $id, ?Closure $apply = null, PatchPhase $phase = PatchPhase::BeforeDrops, array $dependencies = []): DataPatch
    {
        return new class ($id, $apply, $phase, $dependencies) extends DataPatch {
            /** @param list<string> $dependencies */
            public function __construct(
                private readonly string $id,
                private readonly ?Closure $run,
                private readonly PatchPhase $when,
                private readonly array $dependencies,
            ) {
            }

            public function phase(): PatchPhase
            {
                return $this->when;
            }

            public function dependencies(): array
            {
                return $this->dependencies;
            }

            public function apply(Connection $db): void
            {
                DataPatchTest::$ran[] = $this->id;

                if ($this->run !== null) {
                    ($this->run)($db);
                }
            }
        };
    }

    /** @param array<string, DataPatch|array{DataPatch, string}> $patches id => patch, or [patch, hash] */
    private function users(array $patches = [], ?Closure $extra = null): Database
    {
        return $this->define(static function (Database $s) use ($patches, $extra): void {
            $s->table('users', static function (Table $t) use ($extra): void {
                $t->id();
                $t->string('email', 190);

                if ($extra !== null) {
                    $extra($t);
                }
            });

            foreach ($patches as $id => $patch) {
                [$patch, $hash] = is_array($patch) ? $patch : [$patch, 'hash-' . $id];
                $s->dataPatch($id, $patch, $hash);
            }
        });
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->connection, new Config());
    }

    /** @return list<string> */
    private function appliedIds(): array
    {
        return array_keys($this->migrator()->patches()->applied());
    }

    public function testPendingPatchIsAPlanStepAndRunsOnce(): void
    {
        $this->migrator()->apply($this->users());
        $this->insert('users', [['email' => 'A@Example.com'], ['email' => 'b@example.com']]);

        $database = $this->users(['2026_12_01_lowercase_emails' => self::patch(
            '2026_12_01_lowercase_emails',
            static fn (Connection $db) => $db->executeStatement('UPDATE users SET email = LOWER(email)'),
        )]);

        $plan = $this->migrator()->plan($database);
        self::assertCount(1, $plan->steps);
        self::assertSame(Phase::PatchBeforeDrops, $plan->steps[0]->phase);
        self::assertSame('data patch 2026_12_01_lowercase_emails', $plan->steps[0]->description);
        self::assertSame(['-- data patch 2026_12_01_lowercase_emails, sha256 hash-2026_12_01_lowercase_emails'], $plan->steps[0]->sql);
        self::assertStringContainsString('[patch before drops] data patch 2026_12_01_lowercase_emails (safe)', $plan->toText());

        $result = $this->migrator()->apply($database);

        self::assertSame(['2026_12_01_lowercase_emails'], self::$ran);
        self::assertSame(['a@example.com', 'b@example.com'], $this->connection->fetchFirstColumn('SELECT email FROM users ORDER BY id'));

        $applied = $this->migrator()->patches()->applied()['2026_12_01_lowercase_emails'];
        self::assertSame('hash-2026_12_01_lowercase_emails', $applied->hash);
        self::assertSame(AppliedPatch::HOW_APPLIED, $applied->how);
        self::assertSame($result->runId, $applied->runId);
        self::assertNotNull($applied->durationMs);

        // Recorded: never again, and the table is neither planned nor reported.
        $plan = $this->migrator()->plan($database);
        self::assertTrue($plan->isEmpty(), $plan->toText());
        self::assertSame([], $plan->warnings);

        $this->migrator()->apply($database);
        self::assertSame(['2026_12_01_lowercase_emails'], self::$ran);
    }

    public function testBeforeDropsReadsTheDroppedColumnAndWritesTheNewOnes(): void
    {
        $this->migrator()->apply($this->users(extra: static fn (Table $t) => $t->string('full_name', 120)));
        $this->insert('users', [['email' => 'a@x', 'full_name' => 'Ada Lovelace'], ['email' => 'b@x', 'full_name' => 'Alan Turing']]);

        $split = self::patch('2026_12_11_split_full_name', static function (Connection $db): void {
            foreach ($db->fetchAllAssociative('SELECT id, full_name FROM users') as $row) {
                [$first, $last] = explode(' ', (string) $row['full_name'], 2);
                $db->update('users', ['first_name' => $first, 'last_name' => $last], ['id' => $row['id']]);
            }
        });

        $database = $this->users(['2026_12_11_split_full_name' => $split], static function (Table $t): void {
            $t->string('first_name', 60)->nullable();
            $t->string('last_name', 60)->nullable();
            $t->dropColumn('full_name');
        });

        $phases = array_map(static fn (Step $s): Phase => $s->phase, $this->migrator()->plan($database)->steps);
        self::assertSame(Phase::PatchBeforeDrops, $phases[count($phases) - 2]);
        self::assertSame(Phase::Contract, $phases[count($phases) - 1]);

        $this->migrator()->apply($database, allowDestructive: true);

        self::assertSame(
            [['first_name' => 'Ada', 'last_name' => 'Lovelace'], ['first_name' => 'Alan', 'last_name' => 'Turing']],
            $this->connection->fetchAllAssociative('SELECT first_name, last_name FROM users ORDER BY id'),
        );
        self::assertNotContains('full_name', $this->columnNames('users'));
        self::assertTrue($this->migrator()->plan($database)->isEmpty());
    }

    public function testBeforeSchemaRunsBeforeTheUniqueIndexIsCreated(): void
    {
        $this->migrator()->apply($this->users());
        $this->insert('users', [['email' => 'a@x'], ['email' => 'a@x'], ['email' => 'b@x']]);

        $dedupe = self::patch('2026_12_10_dedupe_emails', static function (Connection $db): void {
            $db->executeStatement('DELETE FROM users WHERE id NOT IN (SELECT id FROM (SELECT MIN(id) AS id FROM users GROUP BY email) AS keep)');
        }, PatchPhase::BeforeSchema);

        $database = $this->users(['2026_12_10_dedupe_emails' => $dedupe], static fn (Table $t) => $t->unique('email'));

        $plan = $this->migrator()->plan($database);
        self::assertSame(Phase::PatchBeforeSchema, $plan->steps[0]->phase);

        $this->migrator()->apply($database);

        self::assertSame(['a@x', 'b@x'], $this->connection->fetchFirstColumn('SELECT email FROM users ORDER BY id'));
        self::assertTrue($this->migrator()->plan($database)->isEmpty());
    }

    public function testOrderFollowsPhasesThenDependenciesThenIds(): void
    {
        $database = $this->users([
            'c_after'  => self::patch('c_after', phase: PatchPhase::AfterSchema),
            'b_second' => self::patch('b_second', dependencies: ['d_first']),
            'a_third'  => self::patch('a_third', dependencies: ['b_second']),
            'd_first'  => self::patch('d_first', dependencies: ['z_before']),
            'z_before' => self::patch('z_before', phase: PatchPhase::BeforeSchema),
        ]);

        $plan        = $this->migrator()->plan($database);
        $descriptions = array_map(static fn (Step $s): string => $s->description, $plan->steps);

        self::assertSame([
            'data patch z_before',
            'create table users',
            'data patch d_first (after z_before)',
            'data patch b_second (after d_first)',
            'data patch a_third (after b_second)',
            'data patch c_after',
        ], $descriptions);

        $this->migrator()->apply($database);

        self::assertSame(['z_before', 'd_first', 'b_second', 'a_third', 'c_after'], self::$ran);
    }

    public function testDependencyAlreadyAppliedIsNotNeededInTheFiles(): void
    {
        $this->migrator()->apply($this->users(['first' => self::patch('first')]));

        // first.php was deleted after it ran; second still depends on it.
        $plan = $this->migrator()->plan($this->users(['second' => self::patch('second', dependencies: ['first'])]));

        self::assertSame(['data patch second'], array_map(static fn (Step $s): string => $s->description, $plan->steps));
    }

    public function testDependencyProblemsStopThePlan(): void
    {
        $cases = [
            'unknown' => [['a' => self::patch('a', dependencies: ['nope'])], 'Data patch a depends on nope, which is neither applied nor declared.'],
            'later'   => [
                ['a' => self::patch('a', phase: PatchPhase::BeforeSchema, dependencies: ['b']), 'b' => self::patch('b')],
                'Data patch a (before schema) depends on b, which runs later (before drops).',
            ],
            'cycle' => [
                ['a' => self::patch('a', dependencies: ['b']), 'b' => self::patch('b', dependencies: ['a'])],
                'Data patches depend on each other in a cycle: a -> b -> a.',
            ],
        ];

        foreach ($cases as $name => [$patches, $message]) {
            try {
                $this->migrator()->plan($this->users($patches));
                self::fail('Expected a planning problem: ' . $name);
            } catch (PlanningException $e) {
                self::assertStringContainsString($message, $e->getMessage(), $name);
            }
        }
    }

    public function testChangedPatchIsANoticeAndDoesNotRunAgain(): void
    {
        $this->migrator()->apply($this->users(['fix' => [self::patch('fix'), 'v1']]));

        $plan = $this->migrator()->plan($this->users(['fix' => [self::patch('fix'), 'v2']]));

        self::assertTrue($plan->isEmpty());
        self::assertCount(1, $plan->notices);
        self::assertStringStartsWith('Data patch fix changed after it was applied on ', $plan->notices[0]);

        $status = $this->migrator()->patchStatus($this->users(['fix' => [self::patch('fix'), 'v2']]));
        self::assertSame(PatchStatus::CHANGED, $status[0]->status);
    }

    public function testFailedPatchIsNotRecordedAndRunsOnTheNextApply(): void
    {
        $this->migrator()->apply($this->users());

        $fail     = true;
        $database = $this->users(
            ['boom' => self::patch('boom', static function (Connection $db) use (&$fail): void {
                $db->insert('users', ['email' => 'from-patch', 'name' => 'x']);

                if ($fail) {
                    throw new RuntimeException('patch failed');
                }
            })],
            static fn (Table $t) => $t->string('name', 40)->nullable(),
        );

        try {
            $this->migrator()->apply($database);
            self::fail('Expected the patch to fail');
        } catch (RuntimeException $e) {
            self::assertSame('patch failed', $e->getMessage());
        }

        self::assertSame([], $this->appliedIds());
        // The patch's own changes are rolled back in every database.
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM users'));

        // MySQL and MariaDB keep the schema steps that ran before; the others roll them back too.
        self::assertSame(
            $this->platformIs('mysql'),
            in_array('name', $this->columnNames('users'), true),
        );

        $fail = false;
        $this->migrator()->apply($database);

        self::assertSame(['boom'], $this->appliedIds());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT COUNT(*) FROM users'));
        self::assertTrue($this->migrator()->plan($database)->isEmpty());
    }

    public function testMarkAppliedRecordsWithoutRunning(): void
    {
        $database = $this->users(['done_by_hand' => self::patch('done_by_hand'), 'other' => self::patch('other')]);
        $this->migrator()->apply($this->users());

        self::assertSame(['done_by_hand'], $this->migrator()->markPatchesApplied($database, ['done_by_hand']));
        self::assertSame([], $this->migrator()->markPatchesApplied($database, ['done_by_hand']));

        $this->migrator()->apply($database);
        self::assertSame(['other'], self::$ran);

        $status = $this->migrator()->patchStatus($this->users(['done_by_hand' => self::patch('done_by_hand')]));
        self::assertSame(
            [['done_by_hand', PatchStatus::MARKED], ['other', PatchStatus::NO_FILE]],
            array_map(static fn (PatchStatus $s): array => [$s->id, $s->status], $status),
        );

        $this->expectException(DefinitionException::class);
        $this->migrator()->markPatchesApplied($database, ['unknown']);
    }

    public function testSavedPlanRefusesAChangedPatch(): void
    {
        $plan  = $this->migrator()->plan($this->users(['fix' => [self::patch('fix'), 'v1']]));
        $saved = SavedPlan::fromJson(SavedPlan::fromPlan($plan, $this->connection)->toJson());

        try {
            $this->migrator()->applySaved($saved, $this->users(['fix' => [self::patch('fix'), 'v2']]));
            self::fail('Expected a stale plan');
        } catch (StalePlan $e) {
            self::assertStringContainsString('different plan', $e->getMessage());
        }

        self::assertSame([], self::$ran);

        $this->migrator()->applySaved($saved, $this->users(['fix' => [self::patch('fix'), 'v1']]));
        self::assertSame(['fix'], self::$ran);
    }

    public function testLoaderReadsPatchFilesAndClassNames(): void
    {
        $dir = sys_get_temp_dir() . '/ddm-patches-' . bin2hex(random_bytes(4));
        mkdir($dir . '/module', 0o777, true);

        file_put_contents($dir . '/2026_12_01_anonymous.php', <<<'PHP'
            <?php
            use Doctrine\DBAL\Connection;
            use ErickComp\DeclarativeDatabaseMigrations\Patch\{DataPatch, PatchPhase};

            return new class extends DataPatch {
                public function phase(): PatchPhase { return PatchPhase::AfterSchema; }
                public function apply(Connection $db): void { $db->insert('users', ['email' => 'anonymous']); }
            };
            PHP);

        $class = 'DdmTestNamedPatch' . bin2hex(random_bytes(4));
        file_put_contents($dir . '/module/2026_12_02_named.php', <<<PHP
            <?php
            use Doctrine\\DBAL\\Connection;
            use ErickComp\\DeclarativeDatabaseMigrations\\Patch\\{DataPatch, PatchPhase};

            final class {$class} extends DataPatch {
                public function __construct(private string \$email = 'default') {}
                public function phase(): PatchPhase { return PatchPhase::AfterSchema; }
                public function dependencies(): array { return ['2026_12_01_anonymous']; }
                public function apply(Connection \$db): void { \$db->insert('users', ['email' => \$this->email]); }
            }

            return {$class}::class;
            PHP);

        try {
            $config = new Config(
                patchPaths: [$dir],
                patchResolver: static fn (string $c): DataPatch => new $c('resolved'),
            );
            $database = DefinitionLoader::for($config)->load([]);

            self::assertSame(['2026_12_01_anonymous', '2026_12_02_named'], array_keys($database->dataPatches()));
            self::assertSame(hash_file('sha256', $dir . '/2026_12_01_anonymous.php'), $database->dataPatches()['2026_12_01_anonymous']->hash);

            $database->table('users', static function (Table $t): void {
                $t->id();
                $t->string('email', 190);
            });

            (new Migrator($this->connection, $config))->apply($database);

            self::assertSame(['anonymous', 'resolved'], $this->connection->fetchFirstColumn('SELECT email FROM users ORDER BY id'));

            // Loading again would declare the class twice.
            unlink($dir . '/module/2026_12_02_named.php');
            file_put_contents($dir . '/module/2026_12_01_anonymous.php', '<?php return 42;');

            try {
                DefinitionLoader::for($config)->load([]);
                self::fail('Expected a duplicate id');
            } catch (DefinitionException $e) {
                self::assertStringContainsString('Data patch "2026_12_01_anonymous" is defined twice', $e->getMessage());
            }

            unlink($dir . '/2026_12_01_anonymous.php');
            $this->expectExceptionMessage('must return an instance of');
            DefinitionLoader::for($config)->load([]);
        } finally {
            array_map('unlink', glob($dir . '/{,module/}*.php', GLOB_BRACE) ?: []);
            @rmdir($dir . '/module');
            @rmdir($dir);
        }
    }
}
