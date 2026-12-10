# Changelog

All notable changes to this package are documented here. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the package uses [Semantic Versioning](https://semver.org/).

## [0.7.1] - 2026-12-09

### Fixed
- `migrate:fresh` and `db:wipe` failed on DSQL with SQLSTATE `54000` ("transaction row limit exceeded") once the
  schema held a few dozen tables: Laravel drops them all with one `drop table a, b, ... cascade`, a single transaction,
  and dropping a table deletes a catalog row per column, index and constraint (seen with 57 tables). The schema builder
  now drops tables, views and types (`dropAllTables()`, `dropAllViews()`, `dropAllTypes()`) one statement each, so
  each is its own transaction. Only the objects of the configured `search_path` / `schema` are listed, as in Laravel,
  and `dont_drop` is honored. Views and types are dropped with `if exists` because `cascade` can remove a dependent
  one first.

## [0.7.0] - 2026-12-04

### Changed
- **A write outside a transaction that loses the connection is no longer run again.** Laravel reconnects after a lost
  connection and runs the statement again; for an `INSERT`, `UPDATE`, `DELETE`, `MERGE` or a `WITH` that contains one,
  the server may already have committed it, so the second run failed with `23505` on the row the first one wrote (seen
  against DSQL as duplicate `users_pkey`, `memberships_pkey` and `communes_pkey`) or applied it twice. The driver now
  reconnects and throws `LostConnectionDuringWriteException` (a `QueryException`; the original error is
  `getPrevious()`, the SQLSTATE `getCode()`), whose message says the write may or may not have been applied. Reads are
  still retried, statements inside a transaction behave as before, and the OCC retry (`40001`) and
  `max_connection_age` are unchanged. See "Connection lifetime" in the README.

### Added
- `retry_writes_on_lost_connection` connection setting (default `false`): `true` restores Laravel's retry of writes
  after a lost connection, for a connection whose writes are all idempotent.

## [0.6.1] - 2026-12-01

### Fixed
- An `update()` or `delete()` with `limit()` or `join()`, and `updateOrInsert()` (which runs `limit(1)->update()`),
  failed on DSQL with SQLSTATE `0A000` ("cannot retrieve a system column in this context"): PostgreSQL's grammar
  matches the rows by `ctid`. The query grammar now matches them by the table's primary key, read once per table and
  connection from `pg_constraint`: `where ("id") in (select "alias"."id" ... limit 1)`, composite keys included, with
  the query's joins, aliases, bindings and `orderBy` kept. A table without a primary key throws a `LogicException`
  that says so, instead of the database error. See "Update and delete with `limit()` or `join()`" in the README.
- Unit tests of the compiled SQL, and integration tests against a live cluster (update and delete with limit and with
  join, `updateOrInsert()`, a composite key, a table without a primary key). `DSQL_SCHEMA` sets the schema those
  integration tests create their tables in.

### Changed
- During a deferred `migrate`, `GRANT`, `REVOKE` and `COMMENT ON TABLE` / `COMMENT ON COLUMN` no longer build the
  queued indexes of the tables they name: they only touch the catalog and cannot notice a missing index. An app that
  granted privileges per table built each table's indexes one table at a time, and took about 15 minutes to migrate.
  `COMMENT ON INDEX` is unchanged.

## [0.6.0] - 2026-12-01

### Added
- `identity_cache` connection setting (default `65536`, unchanged) and an `identityCache(n)` column modifier that
  overrides it. DSQL accepts an identity CACHE of 1 or >= 65536: with `1` ids are consecutive across connections
  (with 65536 two connections inserting in turn get 1, 65537, 2, …). Any other value throws an
  `InvalidArgumentException`. See "Identity columns" in the README.
- `max_connection_age` connection setting (seconds, default `3300`): a connection that old is replaced before its next
  statement outside a transaction, ahead of DSQL's 60-minute cut. For queue workers and Laravel Octane (including
  Bref's Octane handler on Lambda), which keep the connection between jobs or requests. `0` turns it off.
- More errors count as a lost connection, so Laravel reconnects and retries the statement: SQLSTATE class `08`,
  `57P01`-`57P03`, `terminating connection due to …`, and `SSL SYSCALL error: EOF detected` after a `FATAL` line,
  which Laravel's own list misses.
- Integration tests: CACHE 1 gives consecutive ids from two connections inserting in turn (and 65536 does not), the
  age-based reconnect through `DB::reconnect()`, a server-ended session retried on a new connection, and an opt-in
  61-minute test (`DSQL_TEST_CONNECTION_LIMIT=1`) of the real cut. All but the opt-in one pass against Floci 2.5.0
  and 2.6.0, which emulate DSQL on PostgreSQL and do not enforce the 60-minute cut.

### Fixed
- The schema grammar's documentation said DSQL requires an identity CACHE >= 65536; CACHE 1 is accepted too.

## [0.5.0] - 2026-11-20

### Changed
- `migrate` builds the indexes of a `dsql` connection together instead of waiting for each one in turn. On a first
  install (no migration recorded) every index is built when the run ends; on a deploy each migration's indexes are
  built when it ends, before it is recorded. A statement that could notice a missing index builds that table's
  indexes first, and a `dropIndex()` of an index not built yet cancels it. See "Index builds during `migrate`" in the
  README. Measured in Arco Cloud, where this ran first: a from-scratch `migrate` went from about 20 minutes to under
  one. Each connection has its own queue; connections of other drivers and the application's `Blueprint` are not
  touched. A `CREATE INDEX ASYNC` written by hand is still awaited on the spot.
- After these builds the driver reads each job's status in `sys.jobs` and checks `pg_index`: a job that failed or
  was cancelled, or an index left invalid, fails the run with the job's details.

### Added
- `index_builds` connection setting: `'deferred'` (default) or `'per-index'` for the previous behaviour, the wait
  after each index in migration order. `'wait_for_indexes' => false` also keeps the previous behaviour.
- Integration tests for these builds: a run whose indexes end up valid, and a unique index over duplicate rows whose
  failed job fails the run. They pass against the emulated DSQL of Floci 2.4.0 and 2.5.0.

## [0.4.2] - 2026-11-15

### Added
- `port` connection setting (default `5432`), passed to the AWS connector. DSQL always listens on 5432; this is for a
  local emulator on another port, such as [Floci](https://github.com/floci-io/floci)'s emulated DSQL. The integration
  tests read `DSQL_PORT` and `DSQL_SSLROOTCERT` too, and pass against Floci 2.5.0.

## [0.4.1] - 2026-11-14

### Changed
- No code changes. Re-release of 0.4.0: Packagist's Composer metadata did not pick up 0.4.0.

## [0.4.0] - 2026-11-14

### Changed
- A unique declared in `Schema::create()` is now an inline `UNIQUE` table constraint in `CREATE TABLE` instead of a
  separate `CREATE UNIQUE INDEX ASYNC`. DSQL builds it with the empty table: it is valid immediately and there is no
  build job to wait for (verified on a live cluster: duplicate rows rejected, `ON CONFLICT` and leading-column
  lookups use it, `NULLS NOT DISTINCT` honoured). A unique added to an existing table, or with an index method, is
  still `CREATE UNIQUE INDEX ASYNC`.
- `dropUnique()` now compiles to `DROP INDEX`, like `dropIndex()`, and the connection turns a `DROP INDEX` naming a
  unique constraint into `ALTER TABLE ... DROP CONSTRAINT`. Either method drops either kind of unique, including
  ones created by 0.3 (indexes) and by this version (constraints).

### Fixed
- The integration test for multi-statement transactions expected a boolean `select ? as b` to come back as `true`;
  with emulated prepares it is the text `'true'`.

## [0.3.1] - 2026-11-04

### Fixed
- A transaction can run more than one statement. pdo_pgsql built against libpq 17+ closes each server-side
  prepared statement with a protocol Close message that Aurora DSQL rejects, which aborted the transaction: the
  second statement failed with SQLSTATE `25P02` ("current transaction is aborted"). Every `dsql` connection now
  uses emulated prepares (`PDO::ATTR_EMULATE_PREPARES`), and the attribute is recorded in the connection's
  `options`.
- With emulated prepares, booleans are bound as `'true'`/`'false'` instead of `1`/`0`, which DSQL would reject for
  a boolean column.

### Documentation
- Under FrankenPHP workers the `putenv('PGSSLROOTCERT=…')` fallback does not reach libpq: the README says to set
  `PGSSLROOTCERT` as a real environment variable there.

## [0.3.0] - 2026-11-02

### Changed
- The package moved to the Multiapi organization: Composer name `multiapi/laravel-aurora-dsql`,
  repository `github.com/multi-api/laravel-aurora-dsql`. It `replace`s `jgamboa/laravel-aurora-dsql`, which is
  abandoned on Packagist with this package as its replacement (its versions up to v0.2.2 stay installable).
- The PHP namespace is now `Multiapi\LaravelAuroraDsql` (service provider
  `Multiapi\LaravelAuroraDsql\DsqlServiceProvider`, auto-discovered). The configuration is unchanged.

### Deprecated
- The `JGamboa\LaravelAuroraDsql` class names. They remain as aliases of the new classes (including for type
  hints and `instanceof`) and are removed in 1.0.

## [0.2.2] - 2026-11-02

### Fixed
- The `dsql` driver applies the connection's `search_path` (or `schema`) on connect, like Laravel's `pgsql`
  driver. Leaving both unset keeps the role's default `search_path`.

## [0.2.1] - 2026-10-21

### Fixed
- Aurora DSQL has no `SAVEPOINT`: the connection reports `supportsSavepoints() === false` and nested
  transactions run inside the outer one.

## [0.2.0] - 2026-10-21

### Added
- Retry of OCC conflicts (SQLSTATE `40001`) for transactions and autocommit writes, with backoff.

### Fixed
- `afterCommit` callbacks of failed OCC attempts are discarded.

## [0.1.1] - 2026-10-08

### Changed
- README, docs, comments, error messages and tests translated to English.

## [0.1.0] - 2026-10-08

### Added
- Initial release: IAM token auth, DSQL-compatible schema builder (inline PK/FK, `ASYNC` indexes, identity)
  and migration helpers.

[0.4.1]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.3.1...v0.4.0
[0.3.1]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.2.2...v0.3.0
[0.2.2]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.2.1...v0.2.2
[0.2.1]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.2.0...v0.2.1
[0.2.0]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/multi-api/laravel-aurora-dsql/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/multi-api/laravel-aurora-dsql/releases/tag/v0.1.0
