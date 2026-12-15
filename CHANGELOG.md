# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the package uses
[Semantic Versioning](https://semver.org) (see "Backward compatibility" in the README).

## [1.0.0]

First stable release.

### Added

- Schema definitions in PHP (`Database`, `Table`, `Column`), compared with the live database
  through Doctrine DBAL 4; plans list every step with its SQL and classify it as safe,
  destructive or blocking.
- Nothing is dropped by omission: `dropColumn()`, `dropTable()`, `renamedFrom()`, `deprecated()`,
  and `--allow-destructive` / `--skip-destructive` / `--skip-destructive-all` on apply.
- `requireEmpty: true` on `dropColumn()` and `dropTable()`, checked at plan and again at apply.
- `backfill()` for NOT NULL columns added to tables with data.
- Split tables (`log_{year}`, with `{year}`, `{month}`, `{yearmonth}`, `{n}` and custom segments), with `ensureAhead`,
  `evolve` (current period onward by default) and `freeze`, the runtime API
  (`tableFor`, `ensure`, `instances`) and the `split-tables:create`, `split-tables:drop` and
  `split-tables:list` commands.
- DBML definitions, with the package's extensions in `/* @ddm */` comments.
- Data patches (`DataPatch`) that run once per database, in the same apply as the schema changes,
  with the `patches` and `patches:mark-applied` commands.
- `schema-from-db`: PHP or DBML definitions generated from an existing database.
- Saved plans (`plan --out`, `apply plan.json`), the `ddm_schema_state` history table
  (`history` command) and a per-database apply lock.
- Ignore lists and an `undeclared` policy per object type.
- The `ddm` console application, and console commands that take their configuration from a
  loader, for adapters.
- Tested on MySQL 8.4, MariaDB 11.4, PostgreSQL 17, SQLite and SQL Server 2022.

[1.0.0]: https://github.com/erickcomp/php-declarative-database-migrations/releases/tag/v1.0.0
