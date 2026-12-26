# Compatibility

What Exponential Tron runs on, and how each part was proven.

## Summary

| Area | Supported | Tested |
|---|---|---|
| Exponential | 6.x (legacy kernel) | 6.0.15 on the development installation |
| PHP | 7.4, 8.0, 8.1, 8.2, 8.3, 8.4, 8.5, 8.6 | every one of them by `tests/matrix.php` |
| Databases | MySQL, MariaDB, PostgreSQL, SQLite, Oracle, Microsoft SQL Server, MongoDB, and every other engine the kernel has a driver and a schema handler for | each of the seven: the whole test suite on the engine through the kernel's driver, in CI (`.github/workflows/engines.yml`); PostgreSQL and MongoDB also on real installations |
| Web servers | Apache with PHP-FPM, nginx with PHP-FPM, Velocity | Apache + PHP-FPM and Velocity |
| MCP protocol | 2025-11-25, 2025-06-18, 2025-03-26, 2024-11-05 | each version over real stdio; HTTP with and without the version header |
| Transports | stdio; streamable HTTP (stateless, JSON answers) | both, end to end |
| Composer packages | none beyond the kernel (`ext-json`) | |

## PHP

`composer.json`: `"php": ">=7.4 <8.7"`, `ext-json`. Suggested: `ext-mbstring` (cuts long text by characters, not
bytes), `ext-pdo_sqlite` (the test suite), `ext-curl` (the HTTP smoke client).

Exponential Tron follows the rule of never dropping a PHP version: code is written for 7.4 (no enums, no readonly properties, no
first-class callable syntax, no `match`) and checked on every version by `php tests/matrix.php`, which lints every file
and runs the suite with each PHP binary it finds. Result of 2026-11-24: PASS on 7.4.33, 8.0.30, 8.1.34, 8.2.36,
8.3.37, 8.4.28, 8.5.13 and 8.6.0-dev; of 2026-12-15 (0.0.0.19): PASS on 7.4.33, 8.5.13 and 8.6.0.

**The installation may need a newer PHP than Exponential Tron.** An Exponential 6.0.15 installation's Composer platform check
asks for PHP 8.4 or later; run `tron.php` with the PHP the installation runs, or it stops with "Composer detected
issues in your platform" before tron starts.

## Exponential

Exponential Tron is an extension of the legacy kernel (a Composer legacy-extension package, installed by
`se7enxweb/exponential-legacy-installer`). It uses only long-standing kernel interfaces: `eZScript` and `eZCLI`,
`eZINI`, `eZDB`, `eZUser::hasAccessTo`, `eZSiteAccess`, module views and the extension autoloads. The administration
views use the admin designs' shared component classes (admin, admin4 and the others). Proven on 6.0.15; it is planned
to ship in the default install of a later 6.0.15 pre-release.

Older lines built on the same legacy kernel are expected to work for the MCP server itself where they run PHP 7.4 or
newer, but they are not tested; the administration views depend on the 6.x admin designs.

## Databases

tron keeps its data in the installation's own database, through the kernel: the kernel's driver runs every statement
and the kernel's schema layer creates the tables. So tron runs on the engines the kernel runs on. The top seven are
proven, each in CI on every push (`.github/workflows/engines.yml`, a leg per engine):

| Engine | Kernel driver (`DatabaseImplementation`) | Schema handler | Transactions | Proven |
|---|---|---|---|---|
| MySQL 8 | `mysqli` (eZMySQLiDB) | eZMysqlSchema | yes | CI: MySQL 8.4 |
| MariaDB | `mysqli` (eZMySQLiDB) | eZMysqlSchema | yes | CI: MariaDB 11.4; real installation (MariaDB 10.11) |
| PostgreSQL | `postgresql` (eZPostgreSQLDB) | eZPgsqlSchema | yes | CI: PostgreSQL 17; real installation (the development installation, PostgreSQL 19) |
| SQLite 3 | `sqlite3` (eZSQLite3DB) | eZSQLiteSchema | yes | CI: SQLite 3; the test suite's own engine |
| Oracle | `oracle` (eZOracleDB, extension ezoracle) | eZOracleSchema | yes | CI: Oracle Database Free 23 |
| Microsoft SQL Server | `sqlserver` (expSQLServerDB) | expSQLServerSchema | yes | CI: SQL Server 2022 |
| MongoDB | `mongodb` (expMongoDB) | expMongoSchema | none (each write stands alone) | CI: MongoDB 7; real installation (MongoDB 8.3, the MongoDB demo database: the translation lookups against a ground truth) |

**One schema for every engine.** `share/db_schema.dba` declares tron's tables in the kernel's engine-neutral format
(the format of the kernel's own `share/db_schema.dba`). `tron.php install` hands the missing tables to the schema
handler of the installation's engine (`dbschema.ini [SchemaSettings]`), which writes that engine's DDL: InnoDB tables
on MySQL, sequences and triggers on Oracle, IDENTITY columns on SQL Server, collections with their unique indexes on
MongoDB. An engine with a driver and a handler but not in the table above (Firebird, DB2, CockroachDB, the MySQL and
PostgreSQL protocol databases ...) gets its tables the same way. There are no per-engine SQL files any more; the
kernel's upgrade check sees tron's tables through the same file.

**Every statement is portable.** All of tron's statements go through `tronDb` with named parameters
(`tronDbKernel` on the installation's eZDB connection, `tronDbPdo` in the tests); identifiers are checked against
`^[a-z_][a-z0-9_]*$`. Windows go through the driver's limit and offset (never `LIMIT` in the text), a list of ids is
cut into groups of 1000 (Oracle's limit), `LIKE` escapes with `ESCAPE '!'`, text columns are never compared in SQL
(Oracle's CLOB takes no comparison and stores the empty text as NULL), and a filter that was a sub-select is two plain
queries. On Oracle, which stores the empty text as NULL, tron's text columns are created nullable and read back as
the empty text, as on every other engine. Savepoints follow the engine: `SAVEPOINT`/`RELEASE` on MySQL, PostgreSQL and SQLite, `SAVEPOINT` on Oracle,
`SAVE TRANSACTION` on SQL Server.

**MongoDB.** The kernel's MongoDB driver translates tron's statements (joins and the language-mask test included)
into MongoDB queries and aggregation pipelines, and reads tron's `share/db_schema.dba` for the column types. It has no
transactions: each write stands alone. tron does what it can without them: a dry run (doc/dry-run.md) writes the rows
it changed back afterwards, so tron's tables end as they were; between the write and the write-back another reader
could see the change for a moment. `tron_status` and `tron.php status` name the engine, its schema handler and this.

Tables: `tron_token`, `tron_audit`, `tron_switch`, `tron_centre_ticket`, `tron_centre_comment`, `tron_centre_link`,
`tron_centre_history`, `tron_plan`, `tron_journal_session`, `tron_journal_step`, `tron_journal_object`, and the skill
store's `tron_skill` and `tron_skill_pack`.

**Upgrading.** An installation that already has tron's tables keeps them: `install` only creates what is missing, on
every engine, so an upgrade from 0.0.0.24 or earlier changes nothing in the database. The SQL files
`sql/{mysql,postgresql,sqlite}/schema.sql` are gone; `tron.php install --dry-run` prints the statements the engine's
handler would run, and `bin/php/tron-schema.php mysql|pgsql|sqlite` still prints tron's own statements for those three.

**Proving it yourself.** `tests/kernel/engine_suite.php` runs the same proof on any engine: it installs the schema
into a scratch database, checks that a second install changes nothing and that the unique indexes hold, then runs the
whole suite with every test's database on the engine; each test that passes on SQLite in memory has to pass there.
See [testing.md](testing.md).

## Web servers and runtimes

| Runtime | Status | Notes |
|---|---|---|
| Apache + PHP-FPM | proven | pass the `Authorization` header (`SetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1` or `CGIPassAuth On`) |
| nginx + PHP-FPM | expected | `fastcgi_params` passes `HTTP_AUTHORIZATION`; not yet proven |
| Velocity | proven | the endpoint and admin views work; workers load new classes and switches only after a restart |
| PHP's built-in server | test suite only | the conformance test runs the HTTP transport through it |
| Load balancers | proven in TCP mode with SNI pass-through | stateless: no stickiness; Exponential Tron on every node first |
| Request filters | proven with exp_request_shield | include `doc/request-shield/tron.rules` |

## MCP clients

Any client that speaks stdio or streamable HTTP with a static bearer header. Configurations for Claude Code, Claude
Desktop, Cursor and VS Code are in [clients.md](clients.md).

| Client capability | Exponential Tron |
|---|---|
| tools, resources, resource templates, prompts, pagination | yes |
| `structuredContent` | from 2025-06-18 on |
| JSON-RPC batches | no (the legacy layer on PHP 7.4 to 8.1: under 2025-03-26 and older) |
| HTTP+SSE (2024-11-05 HTTP transport) | no; use streamable HTTP |
| server-sent streams, progress, cancellation, subscriptions, `listChanged` | not yet (planned) |
| sampling, elicitation, completion, logging/setLevel | not yet (some planned) |
| OAuth 2.1 sign-in | not yet (planned) |

## Optional extensions

| Extension | Brings |
|---|---|
| Katalyst (`sevenx_katalyst`) | the `katalyst` program's three tools; without it they are left out and `tron_status` says why |
| the centre extension (`expcentre`) | the `centre` program switches to its 29 contract tools (`[CentreSettings] Backend=auto`) |
| exp_request_shield | needs the shipped `tron.rules` included for the HTTP endpoint |

---

Copyright (C) 1998 - 2026 Exponential Foundation and 7x; All rights reserved. Licensed under the GNU General Public License v2.0 (or any later version).
