# Declarative Database Migrations for PHP

Describe the schema you want in PHP; the package compares it with the live database,
shows a reviewable plan and applies it. Built on [Doctrine DBAL 4](https://www.doctrine-project.org/projects/dbal.html),
tested on MySQL, MariaDB, PostgreSQL, SQLite and SQL Server.

> Status: early development. The API may change until the first stable release.
> Until then the package is not on Packagist; install it from GitHub (see below).

- **Nothing is dropped by omission.** A column or table that disappears from the definition is
  only reported. Removing it takes an explicit `dropColumn()` / `dropTable()`, and destructive
  steps need `--allow-destructive`.
- **Plan before apply.** Every step is shown with its SQL and classified as safe, destructive or
  blocking (table rewrite).
- **Table families** for manual partitioning (`log_2025`, `log_2026`...): one template, created
  ahead of time, never dropped, past periods left untouched by default.
- **NOT NULL columns on tables with data** get their values through `backfill()`, or the plan
  refuses to run.
- Framework agnostic, with a [Laravel bridge](https://github.com/erickcomp/laravel-declarative-database-migrations).

## Requirements

PHP 8.4+, Doctrine DBAL 4.3+ and the PDO driver of your database.

## Installation

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/erickcomp/php-declarative-database-migrations" }
    ],
    "require": {
        "erickcomp/php-declarative-database-migrations": "dev-main"
    }
}
```

## Defining the schema

Definition files return a closure that receives a `Database`. Every `.php` file under the
configured paths is loaded, in path order.

```php
// database/schema/users.php
use ErickComp\DeclarativeDatabaseMigrations\Definition\{Database, Sql, Table};

return static function (Database $s): void {
    $s->table('users', function (Table $t) {
        $t->id();                                          // unsigned bigint, auto-increment, PK
        $t->string('email', 190)->unique();                // index: users_email_unique
        $t->string('full_name', 120)->renamedFrom('name'); // RENAME COLUMN, data kept
        $t->string('status', 20)->default('active');
        $t->boolean('is_vip')->backfill(false);            // NOT NULL, existing rows get false
        $t->string('email_normalized', 190)->backfill(Sql::raw('LOWER(email)'));
        $t->string('legacy_code', 30)->deprecated();       // becomes nullable; drop it later
        $t->timestamps();
        $t->index(['status', 'created_at']);

        $t->dropColumn('old_flag');                        // idempotent

        $t->forPlatform('mysql', engine: 'InnoDB', charset: 'utf8mb4', collation: 'utf8mb4_0900_ai_ci');
    });

    $s->table('posts', function (Table $t) {
        $t->id();
        $t->foreignId('user_id')->constrained()->cascadeOnDelete();
        $t->string('title');
        $t->text('body')->nullable();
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

Modifiers: `nullable`, `default`, `useCurrent`, `unsigned`, `autoIncrement`, `comment`,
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

## Table families (`log_{year}`)

```php
use ErickComp\DeclarativeDatabaseMigrations\Definition\Evolve;

$s->family('log', 'log_{year}', function (Table $t) {
    $t->id();
    $t->string('level', 10);
    $t->text('message');
    $t->dateTime('created_at');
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
];
```

```bash
vendor/bin/ddm plan                        # show the plan
vendor/bin/ddm plan --sql                  # only the SQL
vendor/bin/ddm plan --exit-code            # exit 2 when there are changes (CI drift check)
vendor/bin/ddm apply                       # asks for confirmation
vendor/bin/ddm apply --force --allow-destructive
```

The CLI also works in projects that are not on Laravel, such as CodeIgniter 3 applications.

## Using it from PHP

```php
use ErickComp\DeclarativeDatabaseMigrations\Config\Config;
use ErickComp\DeclarativeDatabaseMigrations\Execution\Executor;
use ErickComp\DeclarativeDatabaseMigrations\Loader\DefinitionLoader;
use ErickComp\DeclarativeDatabaseMigrations\Plan\Planner;

$config   = new Config(paths: [__DIR__ . '/database/schema'], ignore: ['migrations']);
$database = (new DefinitionLoader())->load($config->paths);
$plan     = (new Planner($connection, $config))->plan($database);

echo $plan->toText();
(new Executor($connection))->apply($plan, allowDestructive: false);
```

## How apply runs

Steps run in phases: renames, new tables, additive changes, backfills, finalization
(NOT NULL, temporary defaults removed), column drops, table drops. On PostgreSQL, SQLite and
SQL Server the whole plan runs in one transaction. MySQL and MariaDB commit every DDL statement,
so steps run one by one; backfills only touch rows that are still NULL, and planning again after
a failure continues from where the database stands.

## Development

```bash
composer install
vendor/bin/phpunit                                         # SQLite in memory

docker compose up -d mysql
DDM_TEST_DATABASE_URL=mysql://root:secret@127.0.0.1:3306/ddm php tests/wait-for-database.php
DDM_TEST_DATABASE_URL=mysql://root:secret@127.0.0.1:3306/ddm vendor/bin/phpunit
```

`docker-compose.yml` lists the URLs for MariaDB, PostgreSQL and SQL Server.
The main property every integration test checks: right after `apply`, a new plan is empty.

## Roadmap

- Schema state table, apply lock and saved plans (`plan --out`, `apply plan.json`)
- `dump`: generate definition files from an existing database, suggesting families
- DBML input
- Data patches (one-off PHP classes run once)
- Views, check constraints

## License

MIT
