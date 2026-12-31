# Changelog

## 4.1.1 — 2026-12-31

- **Fixed:** a change that was made, but whose row could not be read again after it, was neither in the history nor
  in the log. The logger gets an error now; the caller still gets the failure of the read (#48).
- **Fixed:** a logger that throws no longer breaks the reading of the other experiments, no longer reports a saved
  change as failed and no longer rolls `ab-testing:delete` back (#48).
- **Fixed:** a change inside a transaction of yours drops the cached rows also when the cache did not take the marker
  that turns it off, and a cache client that throws an `Error` no longer fails a saved change (#48).

## 4.1.0 — 2026-12-31

Run `./yii migrate:up`: there is a new table, `ab_experiment_changes`. Until then changes
are made as before, each with an error in the log that its history is not written.

- History of the changes: `ab-testing:history`, `DbExperimentRepository::history()`. The
  changing commands take `--by`, the changing methods `actor`.
- `ab-testing:delete` and `DbExperimentRepository::delete()` for an experiment that is not
  running; `ab-testing:cleanup <days>` for the kept variants of experiments stopped long ago.
- Needs `rasuvaeff/ab-testing` 0.2, with the targeting rule `share`. `ab-testing:list` warns
  when such rules of running experiments have one salt and overlap. Update every server
  before the first `share` rule is written: 4.0 takes such a row for one that is not valid.
- A targeting rule of your own needs the second parameter of `matches()`, `?string
  $subjectId`; a `RuleDecoder` of the type `share` is refused.
- A request decodes only the experiments it asks for: with 1000 of them 1 ms instead of 26.
  A row that is not valid is logged when its experiment is asked for, not on every request.
- `symfony/console` 8 is allowed.

## 4.0.0 — 2026-12-30

New code on `rasuvaeff/ab-testing`. See UPGRADE.md.

- **Breaking:** a new schema of two tables without the history of the old one; there is
  no data migration.
- **Breaking:** one `DbExperimentRepository` in place of the provider, the writer and
  the cache decorator; one `DbAssignmentStore`.
- **Breaking:** new params `tablePrefix`, `table`, `assignmentsTable`, `cacheTtl`,
  `cacheKey`. An unknown one throws.
- States `draft`, `running`, `stopped`, and a revision that refuses a change made over
  somebody else's.
- Commands `ab-testing:create`, `update`, `enable`, `disable`, `reweight`, `target`,
  `list`.
- The definition survives the table unchanged on SQLite, PostgreSQL, MySQL and MariaDB;
  all tests run on each.

## 3.2.3 — 2026-11-27

- Fixed: `ab-testing:create` ignored `--run` passed as `1` or `'1'` (an `ArrayInput`, a `CommandTester`, a scheduler wrapping the command) and created a Draft; any truthy value now starts the experiment (#34).

## 3.2.2 — 2026-11-27

- Docs: the agent skill drops the stale "migrations do not register by namespace" section: with `yiisoft/db-migration` ^2.1 `setSourceNamespaces()` works, as the README documents.
- `composer mutation` now runs Infection with `--with-uncovered`, so code the tests execute without naming it in `#[Covers]` is mutated and counted (overall MSI was 87% when measured this way, now 99.7% against `minMsi` 99). Added `DbExperimentProviderTest` (SQLite, previously covered only by the Integration suite), repository tests for duplicate create, the insert race, `upsert` and the update guards (a `ConnectionInterface` double stands in for the race), `down()` migration tests, cache-key derivation tests for `CachedExperimentProvider`, console failure-path tests, and `#[Covers]` on `ConsoleCommandsTest`. `infection.json5` gained the template's signature-default ignore regex and disabled `PublicVisibility`/`ProtectedVisibility`; the mutation work itself needed no `src/` changes.
- Psalm 7.19+: console commands read their string arguments and the `--salt` option through `getArguments()`/`getOptions()` and an `is_scalar()` guard instead of a `(string)` cast Psalm now reports as redundant; a non-string scalar from an `ArrayInput` is still read as its string form (no behaviour change for console input). New tests pin that.

## 3.2.1 — 2026-10-15

### Documentation

- `llms.txt` now covers the whole public API: `DbExperimentRepository`,
  `ExperimentAlreadyExistsException`, `ExperimentCacheInvalidator`,
  `ExperimentSchedule`, the six console command classes, `DbAssignmentStore`
  and the migration classes.
- Link the family documentation site instead of a `vendor/` path that the
  core's `export-ignore` removes.

## 3.2.0 — 2026-09-02

### Added

- Add `LastKnownGoodExperimentProvider::servedStaleOnLastRead()` so health
  checks can distinguish fallback availability from an actually stale read.
- Add configurable `assignments_table` and `table_prefix` wiring for
  `AbAssignmentsTableName` and `DbAssignmentStore`.

### Changed

- Enable the Yii config-plugin's 60-second experiment cache by default; set
  `cache.enabled` to `false` to retain direct DB reads.

### Fixed

- Wrap invalid schedule windows in `InvalidExperimentRowException`.
- Retry the update branch when a concurrent `upsert()` inserts the experiment
  between the existence check and create.

## 3.1.0 — 2026-08-23

### Changed

- Adopt `rasuvaeff/rector-named-literals` and apply the named-argument rule to literal calls (development tooling only; no runtime behaviour changes).

### Fixed

- The bundled migrations can now be applied on MySQL 8. `M260610000000CreateAbExperimentsTable` declared `variants` as `text NOT NULL DEFAULT '{}'` and `M260619000001AddTargetingToAbExperiments` declared `targeting` as `text NULL DEFAULT NULL`; MySQL rejects a literal `DEFAULT` on a TEXT column with error 1101, so the chain aborted at the first migration and the package could not be installed on MySQL at all. Both `DEFAULT` clauses are removed — neither was reachable (the repository always writes `variants`, and `NULL` is already the implicit default of a nullable column), so the change is a no-op on PostgreSQL and SQLite.
- `ExperimentRowMapper` no longer guesses PHP truthiness for the `enabled` column. Every string except `''` and `'0'` used to read as `true`, so an unrecognised representation of *false* — `'f'`, `'false'`, or the raw `"\x00"` a `BIT(1)` column returns through a libmysqlclient-linked PDO build — silently re-enabled a disabled experiment. Known representations are now recognised explicitly (`''`, `0`/`1`, `"\x00"`/`"\x01"`, `f`/`t`, `false`/`true`, `n`/`y`, `no`/`yes`, `off`/`on`, case-insensitive) and anything else throws `InvalidExperimentRowException` rather than failing open on a kill switch.
- `CrossDatabaseRepositoryTest` now builds `ab_experiments` from the real migration chain instead of hand-written SQL, and asserts that a disabled experiment round-trips as disabled on both MySQL and PostgreSQL. Both defects above existed because that test bypassed the package's own migrations.

## 3.0.1 — 2026-08-04

### Fixed

- Require `yiisoft/db-migration` ^2.1, which fixes `setSourceNamespaces()` matching a sibling namespace as a parent (upstream [yiisoft/db-migration#350](https://github.com/yiisoft/db-migration/pull/350)). Drop the manual `Injector::make()` migration workaround from both READMEs.

## 3.0.0 — 2026-08-01

### Added

- `DbAssignmentStore` — server-side sticky assignments keyed by
  `(experiment, subject_id)`, implementing core's
  `ConfigurationAwareAssignmentStore`. `forget()` and `deleteExperiment()`
  cover erasure and cleanup; `subject_id` is personal data when it is a user id.
- `ExperimentSchedule` on `ExperimentRecord` — the planned run window
  (`starts_at` / `ends_at`). Planning data only: it does not affect assignment.
- `LastKnownGoodExperimentProvider` — opt-in decorator serving the last
  successful read during a source outage, logging every fallback at `error`.
- Migrations `M260801000000CreateAbAssignmentsTable` and
  `M260801000001AddScheduleToAbExperiments`.

### Changed

- **Breaking.** Requires `rasuvaeff/yii3-ab-testing` `^2.0`.
- **Breaking.** A row without a `revision` column now throws
  `InvalidExperimentRowException` instead of yielding an experiment with no
  configuration identity — which made sticky stores serve stale variants and
  exposure deduplication lose its key, both silently.

See [UPGRADE.md](UPGRADE.md) for the migration steps.

## 2.1.1 — 2026-08-01

- Docs: the documented `setSourceNamespaces()` migration registration does not
  find the bundled migration and never has — `yiisoft/db-migration` matches the
  PSR-4 map by string prefix and resolves into the core package, so
  `./yii migrate:up` exits 0 having created nothing. Both READMEs now say so and
  give a working `Injector`-based recipe until the upstream fix ships.

## 2.1.0 — 2026-08-01

- Add `ExperimentRepository` / `DbExperimentRepository` with create, upsert,
  enable, disable, reweight and archive operations.
- Add optimistic locking, lifecycle state and timestamps through the additive
  `M260731000000AddOperationalFieldsToAbExperiments` migration.
- Project DB revisions into core's string `configurationId` as `db:<revision>`
  and use the shared extensible targeting codec registry for reads and writes.
- Register `ab-testing:validate`, `list`, `create`, `enable`, `disable` and
  `reweight` console commands.
- Invalidate the configured experiment cache only after successful writes.
- Run the integration suite against MySQL and PostgreSQL as well as SQLite. The
  new PDO driver dev dependencies are pinned in `config.platform` so the
  Docker-image build gate still installs without those extensions.

## 2.0.1 — 2026-07-29

- Recursively validate targeting JSON, including non-empty `and`/`or` lists and
  string-only environment values; all malformed shapes now throw
  `InvalidExperimentRowException`.
- Validate every key and value in a cached experiment registry before returning
  it; poisoned arrays fall back to and are replaced from the inner provider.
- Namespace cache keys by DB table by default and add an optional cache
  `namespace` for tenant/connection isolation.

## 2.0.0 — 2026-07-25

**Breaking.** See [UPGRADE.md](UPGRADE.md) — an installation that already
applied the migration must rewrite one row in the `migration` table.

- The bundled migration moved to `Rasuvaeff\Yii3AbTestingDb\Migration\M260610000000CreateAbExperimentsTable`
  (`src/Migration/`, PSR-4 autoloaded) from a global class in `migrations/`.
  Register it with `setSourceNamespaces()` instead of a `vendor/` path. Being
  autoloadable is what makes it safe to reference in DI at all: with the old
  global class, adding any container definition for it made
  `Yiisoft\Di\Container` fatal at build time in every request, because
  `new ReflectionClass()` ran before the migration runner had required the file.
- **The documented way to rename the table never worked.**
  `M...::class => ['__construct()' => ['table' => ...]]` is ignored:
  `yiisoft/db-migration` builds migrations through `Injector::make()`, which
  resolves arguments by name or type from the container and does not read
  definitions keyed by the migration's class — and a scalar `string $table` has
  no type to resolve. Users following the README silently got the default name.
- The table name is now a typed value object that `Injector` *can* resolve,
  built by `config/di.php` from params. One source of truth: the migration and
  `DbExperimentProvider` cannot disagree any more (in 1.x the runtime read params while the
  migration used its own default, so configuring params pointed the runtime at a
  table the migration had never created).
- New `table_prefix` param, prepended to `table` — a single place to keep
  package tables out of the way of an application's own.
- **Both migrations now take the same value object.** In 1.x each hard-coded its
  own default, so configuring the table produced a `CREATE TABLE my_experiments`
  followed by an `ALTER TABLE ab_experiments` — the targeting column landed on
  the wrong table or the migration failed outright. `MigrationTableNameTest`
  pins this.
- `DbExperimentProvider` validates the table name (through the same value
  object) — in 1.x it interpolated whatever string it was given straight into
  the query builder, with no identifier check at all.


## 1.1.1 — 2026-06-30

- Add `/benchmarks` and `/Makefile` to `.gitattributes` export-ignore.

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## 1.1.1 — 2026-06-27

- Migrate test suite from PHPUnit to Testo. Internal change, no public API impact.

## 1.1.0 — 2026-06-20

- `ExperimentRowMapper` now decodes optional `targeting` JSON column into a
  `TargetingRule` tree (`environment`, `attribute`, `and`, `or` types).
- New migration `M260619000001AddTargetingToAbExperiments`: `ALTER TABLE ab_experiments ADD COLUMN targeting TEXT NULL`.
- Requires `rasuvaeff/yii3-ab-testing ^1.4`.

## 1.0.0 — 2026-06-12

- `DbExperimentProvider` — reads all experiments from a DB table in one query and implements `Rasuvaeff\Yii3AbTesting\ExperimentProvider`.
- `CachedExperimentProvider` — PSR-16 decorator caching the whole experiment set with a TTL; `clear()` invalidates. Any cache failure (including a down backend or a corrupted payload) falls back to the inner provider instead of breaking the request.
- `ExperimentRowMapper` (`@internal`) — maps a DB row to a validated `Experiment`; wraps core validation errors into `InvalidExperimentRowException`.
- `Exception\InvalidExperimentRowException` — thrown on missing/invalid columns, malformed `variants` JSON, or invalid experiment definitions.
- `migrations/M260610000000CreateAbExperimentsTable` — creates the `ab_experiments` table (JSON `variants` column).
- Yii3 config-plugin: binds `ExperimentProvider` (optionally cached) from `config/di.php`; defaults in `config/params.php`.
