---
title: 'Database abstraction'
status: accepted
date: 2026-11-04
last-updated: 2026-12-29
lang: en
domains: [framework, database]
deciders: [leadership]
decision: 'One connection seam over the host connection, pluggable dialects, attribute-described schema, forward-only migrations.'
related: [FW-008, FW-013, FW-015, FW-024]
enforced_by:
  mdgstan: []
  docs: [docs-middag-dev:docs/framework/reference/database-schema-and-migrations.md]
---

# FW-017: Database abstraction

## Context

Persistence and the durable bus have to run over Moodle's database API, WordPress's database API and plain PDO. Inside a host, tables must be created by the host's own schema tooling, so that backup, restore and uninstall see them. A standalone host has no such tooling.

| Design | Why not |
|---|---|
| Always open a PDO or DBAL connection, even inside a host | A second connection means a second transaction, a second set of credentials and a table prefix the host does not know. Moodle's native drivers (`pg_*`, `mysqli`) and WordPress's `$wpdb` do not run on PDO. |
| Call each host's database API directly from the persistence layer | Host APIs reach domain code. |
| Doctrine DBAL as the required abstraction | The fit differs per host. See below. |
| One connection seam that each adapter implements over the host's own connection, pluggable SQL dialects, schema described with attributes and turned into DDL by host tooling or a standalone builder, and forward-only migrations | Chosen. |

Why DBAL is not the required layer:

- DBAL 4 has native `mysqli` and `pgsql` drivers whose connection objects take an existing handle, so a host handle could in principle be wrapped.
- In Moodle that is not practical. The handle is a protected property of Moodle's database driver, reachable only by reflection, and using it directly bypasses Moodle's DML: delegated transactions, query log and count, the `{table}` prefix and read-replica routing.
- In WordPress the handle (`$wpdb->dbh`) is reachable and could be wrapped, but that would give a different layer per host.
- DBAL is therefore an optional piece for standalone schema building, not the connection seam.

## Decision

- All SQL goes through one connection seam: `Middag\Framework\Database\Contract\ConnectionAdapterInterface` (`@api`). It composes `ConnectionInterface` (raw SQL), `RecordConnectionInterface` (record CRUD and streaming), `supports(Capability): bool` and `dialect(): SqlDialectInterface`. It speaks tables, associative-array records, SQL and bind parameters, and no domain type.
- Every adapter raises `MiddagPersistenceException`, with the host exception as `previous`, for a failed statement.
- Each host adapter implements the seam over the host's existing connection, so inside a host the process holds one database connection. The OSS default is `PdoConnectionAdapter`, for standalone use. The standalone composition runs it over the native PDO of the container's DBAL connection and opens `transaction()` on that DBAL connection, so a `doctrine://` dispatch inside it belongs to the same transaction.
- **Nothing leaves inside a transaction (amendment of 2026-12-29; until then only the documentation asked for it).** The mail transport and the HTTP client of the container refuse to send while `AfterCommitQueue::isInside()`, with `OutsideInTransactionException` (`outside_in_transaction`). What left does not come back when the transaction is undone, and the rows stay locked while the other system answers. The refusal is the outermost decorator of both services, put by one compiler pass, so it holds for what a host binds too. `afterCommit()` and a message for a queue are allowed. Where the host or the application opened the transaction around the call, its end is not seen and the work of `afterCommit()` does not run: only the queue serves, and the message of the exception says so. The message is saved with the rest, and undone with it, only when the queue is on the same connection (`doctrine://` in the standalone composition). Any other queue, such as Redis, has it at once, and it stays when the transaction is undone: send it in `afterCommit()`. It counts the call of the library, whoever opened the transaction around it: inside `transaction()` or `executeAtomic()` nothing leaves, also when the host or the application had one open. An adapter runs the work of both through `AfterCommitQueue::during()`, which counts it apart from the boundaries of `afterCommit()`. A transaction of the host, or opened by hand, in which nobody called the library does not count. There is no way to turn it off: one can be added later with no break, and not taken away. Limits: a client or a transport built by hand outside the container, one injected by its own class and not by the contract, a function of the host called directly (`wp_mail()`, `email_to_user()`), and the writing of a file.
- Differences between SQL engines sit behind `SqlDialectInterface`: `StandardSqlDialect`, `MysqlSqlDialect`, `PostgresSqlDialect`, and `PrefixingSqlDialect`, a decorator that prepends a table prefix and delegates the rest. The prefix is a dialect concern, never a caller concern.
- `PostgresSqlDialect` implements every method of the interface in PostgreSQL syntax, with the upsert as `ON CONFLICT (...) DO UPDATE`.
- **Identifiers are quoted in every dialect.** `SqlIdentifier` validates each name (table, column, alias, join, order, group, having, insert, update and upsert columns) and the query builder and the `PdoConnectionAdapter` record helpers then write each dotted segment through `SqlDialectInterface::quoteIdentifier()`: double quotes in the standard and PostgreSQL dialects, backticks in the MySQL dialect, the quote character doubled inside the name. `*` stays bare and an `Expression` is written verbatim. A reserved word (`user`, `order`) and a mixed-case name (`createdAt`) mean the same column on every engine. Host adapters (Moodle, WordPress) own their own quoting and may return the name unchanged. `quoteIdentifier()` is a required method of the interface from 2.0.0.
- **Dialect selection.** `PdoConnectionAdapter` takes an explicit `SqlDialectInterface` when it is given one. Without one, it reads `PDO::ATTR_DRIVER_NAME` of its connection: `mysql` (MySQL and MariaDB) selects `MysqlSqlDialect`, `pgsql` selects `PostgresSqlDialect`, and any other driver, `sqlite` included, selects `StandardSqlDialect`. Host adapters do not select by driver name: each returns the dialect of its host.
- Tables are described with attributes on PHP classes (`#[Table]`, `#[Column]`, `#[Key]`, `#[Index]`). `SchemaAttributeReader` reads them and `SchemaBuilder` holds the descriptors.
- A `SchemaBuilderAdapterInterface` turns descriptors into DDL. Inside a host, the host's tooling does it, so the host sees the tables. Standalone, `MysqlSchemaBuilderAdapter`, `SqliteSchemaBuilderAdapter` or `DbalSchemaBuilderAdapter` does it, and a standalone PostgreSQL database uses the DBAL one. The last one needs `doctrine/dbal`, which is a `suggest`, not a requirement.
- Migrations only move forward. `MigrationRunner` has `install()` and `upgrade(int $oldVersion)`, tracked by a `VersionTrackerInterface`. The base upgrade is additive and idempotent: it creates missing tables and adds missing columns and indexes, and never drops or alters an existing column or index. A subclass overrides `onUpgrade()` for anything more. There is no down step. A rollback is a new forward migration.
- **With no host, the runner records the version (amendment of 2026-12-28).** `upgradeTo(int $version)` runs `install()` and `upgrade()` from the recorded version, and records the new one only when both ended well. A run that died halfway leaves the old version, so the next run does it again. Until then the application had to call `setInstalledVersion()` by itself, and one that forgot ran every upgrade step again each time. `install()` and `upgrade()` alone still record nothing: in Moodle the host records the version, and nothing changes there.
- Coverage is the set of dialects and schema builders that exist. A new engine adds a dialect and a schema builder adapter, and touches nothing above the seam.
- The Model and query-builder layer sits on this seam and is FW-013.

## Symfony/Laravel reference

Packages: `symfony/*` 7.4 is v7.4.25, 8.1 is v8.1.13; `doctrine/dbal` 4.6.0 in both trees; `illuminate/*` is v13.45.0. Symfony has no database abstraction of its own. The nearest piece is `PdoSessionHandler`, which takes a PDO connection and writes per-driver SQL.

| Behaviour | Reference |
|---|---|
| Symfony: PDO by default, with one code path per engine | HttpFoundation `Session/Storage/Handler/PdoSessionHandler.php` constructor 7.4 and 8.1 `:160`, driver read 7.4 and 8.1 `:168`; `createTable()` per-driver DDL 7.4 `:319`, 8.1 `:314` |
| Native DBAL drivers can wrap an existing handle | `doctrine/dbal` 4.6.0 `src/Driver/Mysqli/Connection.php` `:23`, `src/Driver/PgSQL/Connection.php` `:27` |
| Laravel: the connection owns the table prefix | `illuminate/database` `Connection.php` `getTablePrefix()` `:1911`, `setTablePrefix()` `:1922` |
| Laravel: the grammar (dialect) applies the prefix when it wraps a table | `illuminate/database` `Grammar.php` `wrapTable()` `:50`, `getTablePrefix()` `:294` |
| Laravel: migrations run up and down | `illuminate/database` `Migrations/Migrator.php` `run()` `:126`, `runUp()` `:233`, `rollback()` `:271`, `runDown()` `:406`; stub `Migrations/stubs/migration.stub` `up()` `:12`, `down()` `:20` |

Difference between 7.4 and 8.1: none in behaviour. `createTable()` moves five lines.

## Deliberate exceptions

- **No down step, where Laravel's migrator has one.** A down step cannot be proven safe on a host that holds live data, and inside a host the schema is owned by host tooling that only moves forward. A rollback is a new forward migration.
- **A dialect decorator for the prefix, where Laravel keeps the prefix as state on the connection and the grammar.** The decorator lets one adapter reuse the same engine dialect with or without a prefix, and host adapters that already own the prefix (Moodle's `{table}` form) simply do not wrap.
- **No DBAL as the connection.** Reason in Context. The optional `DbalSchemaBuilderAdapter` is only for building schema standalone.
- **Optional dependency for standalone DBAL schema building.** `doctrine/dbal` is in `suggest` and `require-dev`. Standalone users that want it install it.
- **Coverage is limited to the engines that have a dialect and a builder.** There is no generic fallback beyond `StandardSqlDialect`.

## Tests that prove it

| Clause | Test | State |
|---|---|---|
| PDO default for the connection seam, failures wrapped in `MiddagPersistenceException` | tests/Database/PdoConnectionAdapterTest | coded |
| Pluggable dialects, including the prefixing decorator | tests/Database/StandardSqlDialectTest, tests/Database/MysqlSqlDialectTest, tests/Database/PrefixingSqlDialectTest | coded |
| The PostgreSQL dialect limits, locks and upserts in PostgreSQL syntax; identifiers are validated by `SqlIdentifier` and quoted by `quoteIdentifier()` in every dialect | tests/Database/PostgresSqlDialectTest, tests/Database/Matrix/QueryBuilderMatrixTest | coded |
| `PdoConnectionAdapter` selects the dialect from `PDO::ATTR_DRIVER_NAME` and an explicit dialect wins | tests/Database/PdoConnectionAdapterDialectSelectionTest | coded |
| Attribute-described schema | tests/Database/Schema/SchemaAttributeReaderTest, tests/Database/Schema/SchemaBuilderTest | coded |
| Schema builders turn descriptors into DDL | tests/Database/Schema/MysqlSchemaBuilderAdapterTest, tests/Database/Schema/SqliteSchemaBuilderAdapterTest, tests/Database/Schema/DbalSchemaBuilderAdapterTest | coded |
| Install is idempotent; upgrade is additive and tracks the version | tests/Database/Schema/MigrationRunnerTest, tests/Database/Schema/MysqlMigrationRunnerTest | coded |
| `upgradeTo()` records the version only at the end, a run that died halfway runs again, and `install()` and `upgrade()` alone record nothing | tests/Database/Schema/MigrationRunnerTest, tests/Database/Matrix/SchemaMatrixTest | coded |
| Forward-only: `MigrationRunner` has no down, rollback or downgrade method, and `upgrade()` never calls `dropTable()`, `dropColumn()` or `dropIndex()` | tests/Database/Schema/MigrationRunnerForwardOnlyTest | coded |
| `execute()` returns the affected-row count the driver reports (0 for no match and for DDL; changed rows on MySQL-family drivers), also inside `transaction()`; there is no capability to opt out | src/Database/Conformance/ConnectionDialectConformanceTestCase (run by tests/Conformance/ConnectionDialectDefaultsTest on SQLite and tests/Database/Matrix/ConnectionDialectMatrixTest on PostgreSQL, MySQL and MariaDB) | coded |
| In the standalone composition, `transaction()` opens the transaction on the DBAL connection: a `doctrine://` message sent inside it commits or rolls back with the fact | tests/Runtime/StandaloneTransactionTest; tests/Database/Matrix/QueueInTransactionMatrixTest on PostgreSQL, MySQL and MariaDB | coded |
| `transaction()` never returns as if it had saved when a failed statement that the work caught left nothing saved; in `PdoConnectionAdapter` and in the standalone composition the first failure ends the transaction. Limit: when a statement outside the adapter loses a deadlock in MySQL and the work catches it, PDO learns it only at the next statement, which can be saved alone; `transaction()` still throws | src/Database/Conformance/ConnectionDialectConformanceTestCase; tests/Database/Matrix/TransactionEndMatrixTest | coded |
| A `transaction()` inside another one is part of it, in `PdoConnectionAdapter` built by hand as in the standalone composition; one begun by hand on the PDO is refused (amendment of 2026-12-29) | tests/Database/TransactionFailureTest | coded |
| The message of a failure has no text of the database; its cause is a `PDOException` with the SQLSTATE, the number of the driver and the names of the table, the column or the key, and no value of a row (amendment of 2026-12-29). Only a sentence of the server that the library knows stays, with its names; one in another language, one of a trigger, and one about a column that does not exist leave whole. Limit: a statement that the application runs on Doctrine by itself throws the exception of Doctrine, with its text | tests/Database/DriverFailureTest; tests/Database/Matrix/FailureTextMatrixTest | coded |
| An e-mail and a call to another system are refused inside a transaction of the library, whoever bound the transport and the client, and leave after the commit (amendment of 2026-12-29) | tests/Kernel/Container/OutsideTransactionPassTest; tests/Runtime/StandaloneTransactionTest (`whatLeavesIsRefusedInsideTheTransactionAndUndoesIt`) | coded |
| `like` compares as the server does: PostgreSQL tells upper case from lower case, SQLite does not for the letters of ASCII, and MySQL and MariaDB follow the collation of the column. The library does not change it, as Laravel's `where()` does not (limit, 2026-12-29) | none | documented |

## Consumer impact

- **middag-io/moodle:** implements `ConnectionAdapterInterface` over Moodle's DML, returns its own dialect, and keeps the `{table}` prefix there. Tables are created by the XMLDB tooling, so backup, restore and uninstall see them.
- **middag-io/wordpress:** implements the seam over `$wpdb`. Schema SQL for the `#[Table]` classes comes from `SchemaAttributeReader` and is applied on activation, with a version tracker.
- **Demo:** the standalone target uses `PdoConnectionAdapter`, which selects its dialect from the PDO driver. The Moodle and WordPress targets use their adapters. The domain code is the same on all three.
- **Boilerplates:** declare tables with attributes only, write no host SQL, and add migrations as new forward steps.
