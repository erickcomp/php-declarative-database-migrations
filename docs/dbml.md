# DBML definitions

A `.dbml` file can be the single source of truth of the schema: the package reads it, compares
it with the live database and plans, exactly as it does with `.php` definition files. No PHP
mirror is needed, and a project can use only `.dbml`, only `.php` or both.

The file stays plain [DBML](https://dbml.dbdiagram.io/docs/). Everything that is specific to this
package lives in `/* @ddm ... */` block comments, which dbdiagram, dbdocs and converters ignore,
so the diagram does not change. DBML files have every feature of the PHP API except data patches.

```dbml
Table users {
  id "bigint unsigned" [pk, increment]
  email varchar(190) [not null, unique]
  password_hash varchar(255) [not null]
  created_at timestamp [default: `now()`]
}

Table "log_{year}" {
  id "bigint unsigned" [pk, increment]
  user_id "bigint unsigned"
  level varchar(10) [not null]
  message text [not null]
}

Ref: "log_{year}".user_id > users.id [delete: set null]

/* @ddm
Table users {
  history {
    created as clientes [at: '2023-04-01']
    renamed to users [at: '2025-02-10', note: 'English names']
  }
  column password_hash {
    created as senha varchar(32) [at: '2023-04-01']
    renamed to password_hash [at: '2026-11-20']
    type changed from varchar(32) [at: '2026-11-20', note: 'bcrypt']
  }
  options {
    password_hash [backfill: '!']
  }
  dropped {
    column legacy_token varchar(64) { dropped [at: '2026-12-01'] }
  }
}

SplitTable "log_{year}" [ensure_ahead: 1, freeze: '2019, 2020']

dropped Table produtos {
  history { dropped [at: '2026-12-10'] }
}
*/
```

## Principles

- **Intent is kept apart from record.** Part of the `@ddm` block changes the plan (renames,
  drops, backfills); the rest is history only (dates, notes, previous types), for tools that show
  how the schema evolved.
- **Entries stay in the file for good.** Renames and drops are idempotent: a database that is far
  behind, or restored from an old backup, converges on the next apply.
- **Nothing is dropped by omission**, as with PHP definitions.
- Every error names the file, line and column, and nothing is planned.

## Loading

- `.dbml` files are loaded from the same `paths` as `.php` files; a path can also name a file.
- All files (`.php` and `.dbml`) load in path order. A `.php` file loaded later can `extend()` a
  table declared in DBML.
- In each file, the plain DBML is read first, then the `@ddm` blocks of that file.
- `@ddm` blocks are block comments that start with `@ddm`, at file level. One block at the end of
  the file is recommended; several blocks, in one file or many, add up.
- A table declared in two files is an error, unless the second file marks it with
  `Table users [extend]` in its `@ddm` block: its columns and indexes are then added to the table.
- Refs can point to tables in other files; aliases (`Table users as U`) only apply in their file.
- `.dbml` files are part of the definition fingerprint used by saved plans and the state table.

## Plain DBML

A column without `not null` is nullable, as DBML says and as PHP definitions do by default
(unless `php.nullable_by_default` is off, as in the Laravel bridge); `pk` implies NOT NULL. The package keeps DBML's rule so that the diagram, dbdocs and converters
read the same schema as the database.

To avoid a forgotten `not null`, turn on explicit nullability in the configuration:

```php
'dbml' => ['explicit_nullability' => true],
```

Every column (except `pk` ones) must then say `null` or `not null`, or loading fails with the file
and line; `schema-from-db --format=dbml` writes both. Either way, when a column that is NOT NULL in
the database would become nullable, the plan says so: `modify column title (now nullable)`.

### Types

| DBML | PHP equivalent |
| --- | --- |
| `varchar(n)`, `nvarchar(n)`, `character varying(n)`; without `n`: 255 | `string($c, n)` |
| `string` (no length: the database's own, on SQLite and PostgreSQL) | `column($c, 'string')` |
| `char(n)`, `nchar(n)` | `char($c, n)` |
| `text`, `tinytext`, `mediumtext`, `longtext`, `text(n)` | `text($c)` (MySQL length kept) |
| `int`, `integer`, `int4`, `mediumint` | `integer($c)` |
| `bigint`, `int8` | `bigInteger($c)` |
| `smallint`, `int2`, `tinyint` | `smallInteger($c)` |
| `bool`, `boolean` | `boolean($c)` |
| `decimal(p, s)`, `numeric(p, s)` (default 10, 0) | `decimal($c, p, s)` |
| `float`, `double`, `double precision`; `real` | `float($c)`; `smallfloat` |
| `date`, `time` | `date($c)`, `time($c)` |
| `datetime`, `timestamp` | `dateTime($c)` |
| `timestamptz`, `"timestamp with time zone"` | `dateTimeTz($c)` |
| `json`, `jsonb` | `json($c)` (`jsonb` on PostgreSQL) |
| `uuid` | `uuid($c)` |
| `blob`, `bytea`, `longblob`; `binary(n)`, `varbinary(n)` | `binary($c)`, `binary($c, n)` |
| `"bigint unsigned"` (any type + `unsigned`, quoted) | `->unsigned()` |
| the name of an enum of the file | enum column with its values |
| a Doctrine DBAL type name (`datetime_immutable`, `guid`, `ascii_string`...) | `column($c, $type)` |

Any other type is an error.

### Column settings

| DBML | PHP equivalent |
| --- | --- |
| `pk` | `->primary()`; composite keys with `indexes { (a, b) [pk] }` |
| `increment` | `->autoIncrement()` |
| `not null` / `null` | `->notNull()` / `->nullable()` |
| `unique` | `->unique()`, Laravel-style name |
| `default: 10`, `'x'`, `true`, `false`, `null` | `->default(...)` |
| ``default: `now()` `` or `` `CURRENT_TIMESTAMP` `` | `->useCurrent()`; other expressions are errors |
| `note: '...'` | `->comment('...')` |
| `ref: > table.column` | foreign key (see Refs) |

A table `note` becomes the table comment. `check:` is an error for now.

### Indexes

`indexes { email }` and `(a, b)` become `index()`; `[unique]` becomes `unique()`, `[pk]` the
primary key and `[name: 'x']` sets the name. `[type: btree]` is accepted and changes nothing.
`[type: hash]`, expression indexes and `asc`/`desc` are errors. Full-text indexes go in `@ddm`.

### Refs

| Form | Foreign key on |
| --- | --- |
| `a.x > b.y` | `a.x` references `b.y` |
| `a.x < b.y` | `b.y` references `a.x` |
| `a.x - b.y` | the second column (`b.y`); inline, the column that holds the ref |
| `a.(x, z) > b.(y, w)` | composite |
| `a.x <> b.y` | error: many-to-many needs a junction table |

A named Ref (`Ref posts_user_fk: ...`) names the foreign key; otherwise the Laravel convention
applies. `[delete: ...]` and `[update: ...]` take `cascade`, `restrict`, `set null`,
`set default` and `no action`.

### Other elements

- `enum`: its values become the column's values; value notes are ignored.
- `TablePartial` and `~partial` are expanded with DBML's priority rule (the table wins, then the
  last injected partial).
- `public.` is accepted as a schema; other schemas are errors.
- Visual elements are ignored: `Project`, `TableGroup`, sticky `Note`, colors, Ref notes,
  unknown custom settings and `records` marked `[example]`. Other `records` are errors.

## The `@ddm` block

The block holds what DBML cannot express. Inside it the syntax is DBML's (names, settings in
brackets, strings in single quotes, expressions in backticks), read by the same parser. Words
that exist in DBML keep their spelling (`Table`, `indexes`).

| Statement | Where | What it does |
| --- | --- | --- |
| `Table <name> [extend] { ... }` | top level | Opens the sections of a table declared in DBML. `[extend]` adds columns and indexes to a table of another file. |
| `history { ... }` | `Table` | The table's life, in order: `created as <name> [at, note]`, one `renamed to <name> [at, note]` per rename. The last name must be the current one. |
| `column <c> { ... }` | `Table` | The column's life, in order: `created as <name> <type> [at, note]`, `renamed to <name>`, `type changed from <type>`. The last name must be `<c>`. |
| `options { <c> [...] }` | `Table` | One line per column: `backfill` (a literal, or SQL in backticks), `backfill_callback: 'Class::method'` (static callable that receives the row), `backfill_batch`, `deprecated`, `charset`, `collation`, `unsigned`, `fixed`. |
| `indexes { (cols) [fulltext, unique, name] }` | `Table` | Indexes DBML cannot express, in DBML's index syntax. |
| `platform <mysql\|postgresql\|sqlite\|sqlserver> [...]` | `Table` | `forPlatform()`: `engine`, `charset`, `collation`... |
| `dropped { column <c> <type>? [...] { ... } }` | `Table` | Drops the column if it exists. Its life ends with `dropped [at, note, require_empty]`; type and settings are a record only. |
| `SplitTable "<pattern>" [...]` | top level | Options of the split table whose template is `Table "<pattern>"` in the diagram. |
| `dropped Table <name> { ... }` | top level | Drops the table if it exists. Columns and indexes in the body are a record only; `history` ends with `dropped [at, note, require_empty]`; `column` keeps each column's life. |

### Split tables

The template is a quoted table name with the pattern, such as `Table "log_{year}" { ... }`. That
is valid DBML, so a plain viewer shows a table named `log_{year}`, read as "the log table of each
year". Any table whose name contains `{` is a template and is never created as such. Patterns are
those of the PHP API: `{year}`, `{month}`, `{yearmonth}`, `{n}` and `{name:regex}`.

`SplitTable "log_{year}" [...]` options, all optional:

- `name`: defaults to the text before the first `{`, without the trailing `_`;
- `ensure_ahead: n`: `ensureAhead(n)`;
- `evolve`: `current_onward` (default), `all`, `none` or `'since 2026'`;
- `freeze: '2019, 2020'`;
- `instances: 'Class::method'`: static callable that receives the date and returns the keys.

Refs can start at the template (`"log_{year}".user_id > users.id`): every instance gets the
foreign key.

### Renames and drops

- The name chain of a table comes from `history`, and of a column from its `column` section:
  the `created as` name and each `renamed to`, in order. Only the names matter to the plan.
- When the current name does not exist in the database, the plan looks for the most recent name
  of the chain that does, and renames it straight to the current name. When the current name and
  an older one both exist, planning fails.
- An old name that another column or table uses today leaves the chain: the declaration wins.
- A name that is `dropped` and also declared (the object was created again) is kept, and the plan
  shows a notice. With PHP definitions this is an error; in DBML the drop is permanent history.
- A table or column in `ignore` is never dropped, even when it is marked `dropped`.
- Drops are destructive: they need `--allow-destructive`, or stay pending with `--skip-destructive`.
- `require_empty` on a `dropped` line is `requireEmpty: true` of the PHP API: the column is dropped
  only while it holds no value other than NULL, and the table only while it has no rows. Planning
  fails otherwise, and apply checks again right before the DROP. It goes only on `dropped` lines:

  ```
  dropped {
    column old_hash varchar(64) { dropped [at: '2026-12-14', require_empty] }
  }
  ```

### Intent and record

| Entry | Used by the plan | Effect |
| --- | --- | --- |
| Table or column rename | yes | Renames the most recent old name that exists |
| `dropped` (table or column) | yes | Drops it if it exists (destructive) |
| `require_empty` on `dropped` | yes | Drops it only while it is empty |
| `backfill`, `backfill_callback`, `backfill_batch` | yes | Values for NOT NULL columns on tables with rows |
| `deprecated` | yes | The column becomes nullable |
| `SplitTable` | yes | Template, instances ahead, evolve, freeze |
| `platform`, `charset`, `collation`, `unsigned`, `fixed`, `fulltext` | yes | Structure |
| `type changed from`, `at`, `note` | no | Record |
| Definitions inside `dropped Table`, type of a dropped column | no | Record |

The package never writes to a `.dbml` file during plan or apply, and never requires an entry to
be removed. Dates in `at` are free text (`YYYY-MM-DD` recommended) and are not checked.

## PHP API equivalence

| PHP | DBML |
| --- | --- |
| `$s->table('t', fn ...)` | `Table t { ... }` |
| `id()`, `increments()` | `id "bigint unsigned" [pk, increment]`, `id int [pk, increment]` |
| `notNull`, `nullable`, `default`, `useCurrent`, `autoIncrement`, `comment` | `not null`, `null`, `default`, ``default: `now()` ``, `increment`, `note` |
| `unsigned`, `charset`, `collation`, `fixed` | `"type unsigned"`, or `options { c [...] }` in `@ddm` |
| `unique`, `index`, `primary` | `unique`, `pk`, `indexes` |
| `fullText()` | `indexes { (cols) [fulltext] }` in `@ddm` |
| `foreign()`, `constrained()`, `onDelete`, `onUpdate` | `Ref name: a.x > b.y [delete, update]` or inline `ref:` |
| `timestamps()`, `softDeletes()` | the columns written out |
| `renamedFrom()` | `history` and `column` sections |
| `deprecated()` | `options { c [deprecated] }` |
| `backfill(...)` | `backfill`, ``backfill: `SQL` ``, `backfill_callback`, `backfill_batch` |
| `dropColumn()` | `dropped { column ... }` |
| `dropColumn(..., requireEmpty: true)` | `dropped [require_empty]` on the column |
| `$s->dropTable()` | `dropped Table` |
| `$s->dropTable(..., requireEmpty: true)` | `dropped [require_empty]` in its `history` |
| `forPlatform()` | `platform <database> [...]` |
| `$s->extend()` | `Table t [extend]` in `@ddm` (or a `.php` file calling `extend()`) |
| `$s->splitTable(...)` | `Table "log_{year}"` + `SplitTable "log_{year}" [...]` |

## Writing DBML from an existing database

`ddm schema-from-db --format=dbml` writes one `schema.dbml` (or the file named by
`--out path/app.dbml`) with every table and ref, and a `@ddm` block at the end with what DBML
cannot express: split tables, platform options, column charset and collation, full-text indexes.
As with the PHP format, a plan right after it is empty. The generator knows no history, so the
file has no renames or drops.

## Not supported yet

Checks (`check:` and `checks`), `records` without `[example]` (data patches), views, schemas other
than `public`, expression or ordered indexes, `type: hash` and many-to-many refs give a clear error.
