# Declarative Database Migrations for PHP

Describe the schema you want in PHP or [DBML](docs/dbml.md); the package compares it with the live database,
shows a reviewable plan and applies it. Built on [Doctrine DBAL 4](https://www.doctrine-project.org/projects/dbal.html),
tested on MySQL, MariaDB, PostgreSQL, SQLite and SQL Server.

> Stable since 1.0.0 and versioned with [Semantic Versioning](https://semver.org);
> see [Backward compatibility](#backward-compatibility) for what that covers.

- **Nothing is dropped by omission.** A column or table that disappears from the definition is
  only reported. Removing it takes an explicit `dropColumn()` / `dropTable()`, and destructive
  steps need `--allow-destructive`.
- **Plan before apply.** Every step is shown with its SQL and classified as safe, destructive or
  blocking (table rewrite).
- **Split tables** for manual partitioning (`log_2025`, `log_2026`...): one template, created
  ahead of time (also from a cron job), never dropped by omission, past periods left untouched
  by default.
- **NOT NULL columns on tables with data** get their values through `backfill()`, or the plan
  refuses to run.
- **Data patches** for what a schema cannot say (splitting a column, moving rows): PHP classes
  that run once per database, inside the same apply as the schema changes.
- **DBML as the source of truth.** `.dbml` files are read as definitions, with renames, drops,
  backfills and split tables in `/* @ddm */` comments, so the file stays plain DBML.
- Framework agnostic, with a [Laravel bridge](https://github.com/erickcomp/laravel-declarative-database-migrations).

## Requirements

PHP 8.4+, Doctrine DBAL 4.3+ and the PDO driver of your database.

## Installation

```bash
composer require erickcomp/php-declarative-database-migrations
```

Laravel and CodeIgniter 3 projects install their adapter instead, which pulls this package:
[Laravel bridge](https://github.com/erickcomp/laravel-declarative-database-migrations),
[CodeIgniter 3 adapter](https://github.com/erickcomp/codeigniter3-declarative-database-migrations).

## Defining the schema

Definition files return a closure that receives a `Database`. Every `.php` file under the
configured paths is loaded, in path order.

Columns accept NULL unless they say `notNull()`, as in SQL and DBML. Primary key columns
(`id()`, `primary()`) are always NOT NULL. To use Laravel's rule instead (NOT NULL unless
`nullable()`), set `'php' => ['nullable_by_default' => false]`; the Laravel bridge does that by
default. The rule applies to every PHP definition file; DBML files always follow DBML's.

```php
// database/schema/users.php
use ErickComp\DeclarativeDatabaseMigrations\Definition\{Database, Sql, Table};

return static function (Database $s): void {
    $s->table('users', function (Table $t) {
        $t->id();                                          // unsigned bigint, auto-increment, PK
        $t->string('email', 190)->notNull()->unique();     // index: users_email_unique
        $t->string('full_name', 120)->notNull()->renamedFrom('name'); // RENAME COLUMN, data kept
        $t->string('nickname', 40);                        // nullable: no notNull()
        $t->string('status', 20)->notNull()->default('active');
        $t->boolean('is_vip')->notNull()->backfill(false); // existing rows get false
        $t->string('email_normalized', 190)->notNull()->backfill(Sql::raw('LOWER(email)'));
        $t->string('legacy_code', 30)->deprecated();       // becomes nullable; drop it later
        $t->timestamps();
        $t->index(['status', 'created_at']);

        $t->dropColumn('old_flag');                        // idempotent

        $t->forPlatform('mysql', engine: 'InnoDB', charset: 'utf8mb4', collation: 'utf8mb4_0900_ai_ci');
    });

    $s->table('posts', function (Table $t) {
        $t->id();
        $t->foreignId('user_id')->notNull()->constrained()->cascadeOnDelete();
        $t->string('title')->notNull();
        $t->text('body');
        $t->timestamps();
    });

    $s->dropTable('old_stuff');
};
```

Index and foreign key names follow Laravel's convention (`users_email_unique`,
`posts_user_id_foreign`), so databases created by Laravel migrations compare equal.

### Column types

`id`, `increments`, `string`, `char`, `text`, `integer`, `unsignedInteger`, `bigInteger`,
`unsignedBigInteger`, `smallInteger`, `boolean`, `decimal`, `float`, `date`, `time`, `dateTime`,
`dateTimeTz`, `json`, `uuid`, `binary`, `foreignId`, `timestamps`, `softDeletes`, and
`column($name, $dbalTypeName)` for any Doctrine DBAL type.

Modifiers: `notNull`, `nullable`, `default`, `useCurrent`, `unsigned`, `autoIncrement`, `comment`,
`charset`, `collation`, `unique`, `index`, `primary`, `constrained`, `renamedFrom`,
`deprecated`, `backfill`.

## Removing a column

Without downtime, in two deploys:

```php
// Deploy 1: the code stops using the column
$t->string('legacy_code', 30)->deprecated();   // nullable, so inserts without it work

// Deploy 2: the column goes away
$t->dropColumn('legacy_code');
```

Indexes and foreign keys that use the dropped column are dropped with it. On SQL Server,
default constraints are handled too.

### Dropping only what is empty (`requireEmpty`)

When you believe nothing uses a column any more and want the package to confirm it, drop it with
`requireEmpty: true`. The column is dropped only while it holds no value other than NULL; a table
dropped this way must have no rows.

```php
$t->dropColumn('old_hash', requireEmpty: true);
$t->dropColumn('a', 'b', requireEmpty: true);          // applies to both
$s->dropTable('old_sessions', requireEmpty: true);
```

- `plan` counts what would be lost (`SELECT COUNT(*) ... WHERE old_hash IS NOT NULL`, or the rows
  of the table) and fails when that is not zero:
  `Column users.old_hash has 1234 non-null value(s); requireEmpty: true forbids dropping it.`
  Empty strings and zeros are values.
- `apply` runs the same count again right before the DROP, in the same step, so data written
  between `plan` and `apply` (or after a saved plan was made) is never lost. When it finds data it
  stops: PostgreSQL, SQLite and SQL Server roll the whole apply back; MySQL and MariaDB stop before
  the DROP, and the next apply resumes.
- A pending data patch that runs before the drops (`BeforeSchema` or `BeforeDrops`) may be what
  empties the column. Then `plan` only warns, and the check in `apply`, after the patch, decides.
- `--allow-destructive` does not override `requireEmpty`: to drop data, remove `requireEmpty`.
  `--skip-destructive` leaves the drop and its check out. A column or table that is already gone
  is not checked.
- A `NOT NULL` column has a value in every row, so it passes only when the table is empty. Declare
  it `->deprecated()` first (it becomes nullable), clear it, then drop it with `requireEmpty`.

## Adding a NOT NULL column

| Case | What the plan does |
| --- | --- |
| Empty table | `ADD COLUMN ... NOT NULL` |
| `default('x')` | `ADD COLUMN ... NOT NULL DEFAULT 'x'` |
| `backfill(false)` (literal) | `ADD COLUMN` with a temporary default, then drops the default |
| `backfill(Sql::raw('...'))` | adds the column as nullable, `UPDATE` in batches by primary key, then `NOT NULL` |
| `backfill(fn (array $row) => ...)` | same, with the value computed in PHP row by row |
| none of the above, table has rows | the plan fails before running anything |

The same applies when an existing nullable column becomes `NOT NULL` and holds NULLs.

## Split tables (`log_{year}`)

A split table is one logical table stored as many tables that share a structure and a name
pattern, such as one log table per year.

```php
use ErickComp\DeclarativeDatabaseMigrations\Definition\Evolve;

$s->splitTable('log', 'log_{year}', function (Table $t) {
    $t->id();
    $t->string('level', 10)->notNull();
    $t->text('message')->notNull();
    $t->dateTime('created_at')->notNull();
    $t->index(['level', 'created_at']);       // log_2026_level_created_at_index
})
    ->ensureAhead(1)                           // current year and the next one always exist
    ->evolve(Evolve::since(2026))              // default: Evolve::currentOnward()
    ->freeze(['2019', '2020']);                // legacy instances: protected, never altered
```

- Tables matching the pattern are never dropped and never reported as undeclared.
- New instances are created from the template, not with `CREATE TABLE ... LIKE`.
- Template changes reach only the instances `evolve` selects. By default that is the current
  period and the following ones: past log tables are treated as immutable. Other instances that
  differ from the template are listed as notices.
- Patterns: `{year}`, `{month}`, `{yearmonth}`, `{n}` and custom `{name:regex}` segments.

### Split table commands

`apply` creates the tables `ensureAhead()` requires, but deploys are not always frequent enough
for a new year. These commands manage split tables between deploys:

```bash
vendor/bin/ddm split-tables:create                 # missing tables of every split table (for cron)
vendor/bin/ddm split-tables:create log --ahead=2   # this time up to two periods ahead
vendor/bin/ddm split-tables:create --dry-run       # only show what would be created
vendor/bin/ddm split-tables:list                   # every table: current, missing, frozen, differing
vendor/bin/ddm split-tables:drop log 2019 2020     # shows row counts and asks for confirmation
vendor/bin/ddm split-tables:drop log --before=2022 --force
```

```
log (log_{year}, ensureAhead 1, evolve: current period onward)
  log_2019  frozen
  log_2024  differs from the template, kept as it is (not evolved)
  log_2026  current, matches the template
  log_2027  missing: created by the next apply or split-tables:create
```

- `split-tables:create` only creates tables from the template. It never alters nor drops, so it
  needs no confirmation. The argument takes split table names or patterns (default: all).
- `split-tables:drop` is always destructive. It refuses the current period, later ones and any
  table the definition requires (`ensureAhead()`, `instances()`), since the next apply would
  create it again, empty; it also refuses keys that do not exist. Without a terminal it needs
  `--force`. Frozen tables can be dropped; the command then reminds you to take them out of
  `freeze()`.
- Both take the apply lock and are recorded in the state table (`history` shows them with
  source `split-tables:create` / `split-tables:drop`).

Applications that create tables on demand use the runtime API:

```php
use ErickComp\DeclarativeDatabaseMigrations\SplitTables\SplitTables;

$splitTables = new SplitTables($connection, $database);
$table = $splitTables->tableFor('log', new DateTimeImmutable());   // "log_2026"
$splitTables->ensure('log', 2027);                                 // creates log_2027 if missing
```

## DBML definitions

`.dbml` files in `paths` are definitions too, alongside `.php` files. Package-specific entries
(renames with their history, drops, backfills, split tables, platform options, full-text indexes)
go in `/* @ddm ... */` comments, so dbdiagram, dbdocs and converters still read the file.

```dbml
Table users {
  id "bigint unsigned" [pk, increment]
  email varchar(190) [not null, unique]
  password_hash varchar(255) [not null]
}

/* @ddm
Table users {
  column password_hash {
    created as senha varchar(32) [at: '2023-04-01']
    renamed to password_hash [at: '2026-11-20']
  }
  dropped {
    column legacy_token { dropped [at: '2026-12-01'] }
  }
}

dropped Table produtos
*/
```

Renames and drops stay in the file for good and are idempotent. In DBML a column without
`not null` is nullable, as in every DBML tool; `'dbml' => ['explicit_nullability' => true]` makes
each column say `null` or `not null`, and the plan flags any column that would become nullable. The full reference, with the type mapping and the PHP equivalent of every
feature, is in [docs/dbml.md](docs/dbml.md).

## Configuration and CLI

```php
// ddm.php
return [
    'connection' => ['url' => 'mysql://app:secret@127.0.0.1:3306/app'],  // or DBAL params, or fn (): Connection
    'paths'      => ['database/schema'],
    'ignore'     => ['migrations', 'telescope_*', '/^tmp_\d+$/', 'users.legacy_*'],
    'undeclared' => [                          // report (default for tables/columns), fail or prune
        'tables'       => 'report',
        'columns'      => 'report',
        'indexes'      => 'prune',
        'foreign_keys' => 'prune',
    ],
    'state_table'  => 'ddm_schema_state',      // default; always ignored by the planner
    'lock_timeout' => 60,                      // seconds an apply waits for another one
    'php'          => ['nullable_by_default' => true],     // false: Laravel's rule, NOT NULL unless nullable()
    'dbml'         => ['explicit_nullability' => false],  // true: every DBML column says null or not null
    'patches'      => ['database/patches'],    // default: database/patches when it exists
    'patches_table' => 'ddm_data_patches',     // default; always ignored by the planner
];
```

```bash
vendor/bin/ddm plan                        # show the plan
vendor/bin/ddm plan --sql                  # only the SQL
vendor/bin/ddm plan --exit-code            # exit 2 when there are changes (CI drift check)
vendor/bin/ddm plan --out plan.json        # save the plan to review and apply later
vendor/bin/ddm apply                       # asks for confirmation
vendor/bin/ddm apply --force --allow-destructive
vendor/bin/ddm apply --allow-destructive --skip-destructive=orders,users.legacy_hash
vendor/bin/ddm apply --skip-destructive-all  # run everything else; destructive steps stay pending
vendor/bin/ddm apply plan.json             # run a saved plan, only if it is still valid
vendor/bin/ddm history                     # latest applies, from the state table
vendor/bin/ddm patches                     # data patches: pending, applied, marked, changed
vendor/bin/ddm patches:mark-applied 2026_12_11_split_full_name   # record without running
vendor/bin/ddm schema-from-db              # write definition files from the existing database
vendor/bin/ddm schema-from-db --format=dbml --out database/schema/app.dbml
```

`--skip-destructive` takes tables (a table drop) or `table.column` (a column drop or a narrowing
type change). The named steps are left out and stay pending: the next plan shows them again, and
the state table records them as skipped. A name that matches no destructive step is an error and
nothing runs. It also works with `apply plan.json`.

The CLI also works in projects that are not on Laravel, such as CodeIgniter 3 applications.

## Starting from an existing database (`schema-from-db`)

`schema-from-db` writes the definition files that describe the database as it is, so a project
that already has a schema can adopt the package without writing it by hand.

```bash
vendor/bin/ddm schema-from-db                                 # writes to the first of "paths"
vendor/bin/ddm schema-from-db --out database/schema --tables='users,log_*'
vendor/bin/ddm schema-from-db --split-table='log_{year}'      # use this pattern instead of guessing
vendor/bin/ddm schema-from-db --no-split-tables               # one file per table
vendor/bin/ddm schema-from-db --dry-run                       # print the files, write nothing
vendor/bin/ddm schema-from-db --force                         # overwrite files that already exist
```

```
Read 4 tables.
  users                                    -> database/schema/users.php
  log_2024, log_2025, log_2026             -> database/schema/log.php  (suggested split table "log", pattern log_{year})
Notices:
  - log_2027 does not exist: ensureAhead(0) keeps the plan empty; use ensureAhead(1) to create it on the next apply.
  - log_2024 differs from the template (missing column: context). Frozen in the definition.
A plan with these files shows no changes. Review them before committing.
```

```php
// database/schema/log.php
// Generated by `ddm schema-from-db` from MySQL (app) on 2026-12-09. Review before committing.
// Columns accept NULL unless they say notNull() (php.nullable_by_default is on).
// Suggested split table: log_2024, log_2025, log_2026 match "log_{year}". The template comes from log_2026.
// log_2024 differs from the template (missing column: context), so it is frozen.

return static function (Database $s): void {
    $s->splitTable('log', 'log_{year}', static function (Table $t): void {
        $t->id();
        $t->string('level', 10)->notNull();
        $t->text('message')->notNull();
        $t->json('context');
        $t->dateTime('created_at')->notNull();
        $t->index(['level', 'created_at']);
        $t->forPlatform('mysql', engine: 'InnoDB', charset: 'utf8mb4', collation: 'utf8mb4_0900_ai_ci');
    })
        ->ensureAhead(0) // log_2027 does not exist yet; ensureAhead(1) creates it on the next apply
        ->freeze(['2024']);
};
```

- **Right after it, the plan is empty.** It plans with the files it wrote and lists
  anything they do not reproduce.
- Columns use the shortest form the database declares the same way (`id()`, `string('email', 190)->notNull()`,
  `timestamps()`, `foreignId('user_id')->constrained()`); the explicit `column($name, $type)` form
  is the fallback. Index and foreign key names are written only when they do not follow the
  naming convention. On MySQL and MariaDB, engine, charset and collation go in `forPlatform()`.
- **Split tables**: tables whose names differ only by a number (`log_2025`, `events_202611`,
  `events_2026_11`, `shard_3`) and that share most of their columns are written as one split table.
  The newest table gives the template. Older tables that differ from it are frozen, so they stay
  as they are and the plan does not report them. `ensureAhead()` covers the periods that already
  exist, so nothing is created.
- Tables in `ignore`, the state table, and tables that the definition files already declare are
  left out, so a schema can be adopted a few tables at a time. Ignored columns are left out too.
- Existing files are not overwritten without `--force`.
- `--format=dbml` writes one DBML file instead (`schema.dbml`, or the `.dbml` file named by
  `--out`), with split tables and platform options in a `@ddm` block. See [DBML definitions](docs/dbml.md).

## Data patches

For changes the declarative schema cannot express, such as splitting a column in two, moving
rows between tables or removing duplicates before a unique index, write a data patch: a PHP
file in `database/patches` (or the `patches` paths) that returns a `DataPatch`. The file name,
without `.php`, is the id of the patch and must be unique.

```php
// database/patches/2026_12_11_split_full_name.php
use Doctrine\DBAL\Connection;
use ErickComp\DeclarativeDatabaseMigrations\Patch\{DataPatch, PatchPhase};

return new class extends DataPatch {
    public function phase(): PatchPhase { return PatchPhase::BeforeDrops; }   // the default
    public function dependencies(): array { return ['2026_12_01_fix_emails']; }

    public function apply(Connection $db): void
    {
        foreach ($db->fetchAllAssociative('SELECT id, full_name FROM users WHERE first_name IS NULL') as $row) {
            [$first, $last] = explode(' ', $row['full_name'], 2) + [1 => ''];
            $db->update('users', ['first_name' => $first, 'last_name' => $last], ['id' => $row['id']]);
        }
    }
};
```

```php
// database/schema/users.php, in the same deploy
$t->string('first_name', 60);
$t->string('last_name', 60);
$t->dropColumn('full_name');
```

A pending patch is a step of the plan and runs inside `apply`, at the moment its phase says:

| Phase | Runs |
| --- | --- |
| `BeforeSchema` | before any schema change (e.g. remove duplicates before a unique index is created) |
| `BeforeDrops` (default) | once new tables and columns exist and backfills ran, before columns and tables are dropped |
| `AfterSchema` | after every schema change |

```
6. [patch before drops] data patch 2026_12_11_split_full_name (after 2026_12_01_fix_emails) (safe)
   -- data patch 2026_12_11_split_full_name, sha256 5f1c...
7. [contract] drop column users.full_name (destructive)
```

- Inside a phase, a patch runs after the pending patches it depends on, then in id order. A
  dependency must be applied already or run in the same phase or an earlier one; an unknown
  dependency or a cycle stops the plan.
- Each patch that runs is recorded in `ddm_data_patches` (id, sha256 of the file, when, how long,
  which apply) in the same transaction as its changes, and never runs again. A patch file that
  changes after it ran is reported as a notice and does not run again: to run a new version,
  give it a new file name. Deleting the file of an applied patch changes nothing.
- On PostgreSQL, SQLite and SQL Server the patches run in the transaction of the whole plan. On
  MySQL and MariaDB each patch runs in its own transaction; when one fails, the steps before it
  stay and the next apply continues from there. Patches change data only: DDL inside a patch
  would commit the transaction on MySQL and MariaDB, and the schema belongs to the definitions.
- Pending patches count as changes for `plan --exit-code`. A saved plan holds the hash of each
  patch file, so `apply plan.json` refuses to run a patch that changed after the review.
- `ddm patches` lists every patch and its status; `ddm patches:mark-applied <id>...` records
  patches as applied without running them, for changes already made by hand.
- A patch file may also return a class name (`return SplitFullName::class;`). The class is built
  with `new`, or with the `patch_resolver` closure of the configuration; the Laravel bridge
  resolves it from the container, so its constructor can receive dependencies.
- Data patches are PHP only; DBML files do not declare them.

## Saved plans

`plan --out plan.json` writes the plan to a file: every step with its SQL, a hash of the steps,
a hash of the database structure it was planned against and a hash of the definition files.
Review it (or attach it to the pull request), then run exactly that with `apply plan.json`.

Before running anything, `apply plan.json` plans again and refuses, changing nothing, when:

- the structure of the managed tables changed since the plan was made (columns, indexes,
  foreign keys; ignored tables and columns do not count);
- planning now gives different steps: the definition changed, rows arrived and an added
  NOT NULL column now needs a backfill, or a new year needs a new split table instance;
- the file was edited (the steps no longer match their hash), or it was made for another
  kind of database.

The definition files are still needed at apply time: PHP backfill callbacks and statements that
depend on the live table (SQL Server default constraints) are rebuilt from them, and the check
above guarantees they are the ones that were reviewed. `--allow-destructive` is still required
for destructive steps.

## State table and apply lock

Every `apply` that changes something is recorded in `ddm_schema_state` (created on the first
apply, name set by `state_table`): status (`running`, `applied`, `failed`), whether it came from
a saved plan, the steps with their SQL, how many ran, the error, the hashes of the definition
and of the database before and after, start time, duration, and `user@host`. `ddm history`
lists it. The planner never reads this table: the diff is always against the live database.

On MySQL and MariaDB, where each DDL commits on its own, the number of steps done is updated
after every step, so a failed run shows where it stopped; planning again continues from there.
On the other databases a failure rolls everything back and the run is recorded as failed with
no steps done.

Two applies never run at the same time on the same database. `apply` takes a lock before
planning, so a deploy that waited plans against what the other one left. The lock belongs to
the database session (it goes away if the process dies): `GET_LOCK()` on MySQL and MariaDB,
an advisory lock on PostgreSQL, `sp_getapplock` on SQL Server, and `flock()` on a
`<database>.ddm-lock` file next to a SQLite database. After `lock_timeout` seconds the apply
gives up and changes nothing.

## Using it from PHP

```php
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Generation\DefinitionGenerator;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Migrator;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Plan;
use ErickComp\DeclarativeDatabaseMigrations\Plan\SavedPlan;

$config   = new Config(paths: [__DIR__ . '/database/schema'], ignore: ['migrations']);
$database = DefinitionLoader::for($config)->load($config->paths);
$migrator = new Migrator($connection, $config);

echo $migrator->plan($database)->toText();

// Lock, plan, review, apply, record in the state table.
$migrator->apply($database, allowDestructive: false, review: function (Plan $plan): bool {
    echo $plan->toText();

    return true;                                       // false cancels
});

// Saved plans
SavedPlan::fromPlan($migrator->plan($database), $connection)->write('plan.json');
$migrator->applySaved(SavedPlan::read('plan.json'), $database);

$migrator->state()->history();                         // list<StateRecord>, newest first

// Data patches: loaded from $config->patchPaths by DefinitionLoader, or registered in code
$database->dataPatch('2026_12_11_split_full_name', new SplitFullName());
$migrator->patchStatus($database);                     // list<PatchStatus>
$migrator->markPatchesApplied($database, ['2026_12_11_split_full_name']);

// Split tables (what the split-tables commands run)
$migrator->createSplitTables($database);              // missing tables; ['log'], ahead: 2 to narrow or widen
$migrator->dropSplitTables($database, 'log', ['2019'], review: fn (Plan $plan): bool => true);
$migrator->splitTableStatus($database);               // list<InstanceStatus>

// Definition files that describe the database (tables already in $database are left out)
$result = (new DefinitionGenerator($connection, $config))->generate($database);

foreach ($result->files as $name => $code) {
    file_put_contents(__DIR__ . '/database/schema/' . $name, $code);
}
```

`Planner` and `Executor` are still available on their own, without lock or state table.

### Commands in your own console application

The CLI commands read `ddm.php` by default. A framework adapter can give them its own
configuration instead: pass a loader, and the name users type, to each command. The `--config`
option is then left out.

```php
use ErickComp\DeclarativeDatabaseMigrations\Console\{ConfigFile, PlanCommand, ApplyCommand};
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\InputInterface;

$loader = static fn (InputInterface $input): ConfigFile => ConfigFile::fromArray([
    'connection' => ['url' => 'mysql://app:secret@127.0.0.1/app'],
    'paths'      => ['database/schema'],               // relative to the base directory below
], __DIR__, 'my-app configuration');

$application = new Application('my-app');
$application->addCommands([new PlanCommand($loader, 'my-app'), new ApplyCommand($loader, 'my-app')]);
$application->run();
```

## How apply runs

Steps run in phases: data patches before the schema, renames, new tables, additive changes,
backfills, finalization (NOT NULL, temporary defaults removed), data patches before drops,
column drops, table drops, data patches after the schema. On PostgreSQL, SQLite and
SQL Server the whole plan runs in one transaction. MySQL and MariaDB commit every DDL statement,
so steps run one by one; backfills only touch rows that are still NULL, and planning again after
a failure continues from where the database stands. See [State table and apply lock](#state-table-and-apply-lock).

## Development

```bash
composer install
vendor/bin/phpunit                                         # SQLite in memory
phpstan analyse                                            # static analysis (phpstan.neon.dist)

docker compose up -d mysql
DDM_TEST_DATABASE_URL=mysql://root:secret@127.0.0.1:3306/ddm php tests/wait-for-database.php
DDM_TEST_DATABASE_URL=mysql://root:secret@127.0.0.1:3306/ddm vendor/bin/phpunit
```

`docker-compose.yml` lists the URLs for MariaDB, PostgreSQL and SQL Server.
The main property every integration test checks: right after `apply`, a new plan is empty.

## Backward compatibility

From 1.0.0 on, a breaking change to any of the following only ships in a new major version:

- the definition API: `Database`, `Table`, `Column`, `SplitTable`, `Evolve`, `Sql` and the rest of
  the `Definition` namespace, as used in definition files;
- the DBML dialect, including the `/* @ddm */` blocks ([docs/dbml.md](docs/dbml.md));
- data patches: `DataPatch`, `PatchPhase`;
- configuration keys and their defaults;
- the CLI: command names, options, arguments and exit codes;
- the PHP entry points described in [Using it from PHP](#using-it-from-php): `Config`,
  `ConfigFile`, `DefinitionLoader`, `Migrator`, `Planner`, `Plan`, `Step`, `SavedPlan`,
  `Executor`, `SplitTables`, `DefinitionGenerator` and the console command classes, plus the
  exceptions they throw;
- the tables the package writes (`ddm_schema_state`, `ddm_data_patches`): a minor version that
  changes their layout updates existing tables by itself.

Not covered: classes and methods marked `@internal`, the exact SQL and wording of plan output,
and the generated definitions of `schema-from-db` (they may get better, and change, in minor
versions). A minor version may add methods to the definition classes, so do not extend them.

## Roadmap

- Views, check constraints

## License

MIT
