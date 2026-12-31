# rasuvaeff/yii3-ab-testing-db

[![Stable Version](https://img.shields.io/packagist/v/rasuvaeff/yii3-ab-testing-db.svg?label=stable)](https://packagist.org/packages/rasuvaeff/yii3-ab-testing-db)
[![Total Downloads](https://img.shields.io/packagist/dt/rasuvaeff/yii3-ab-testing-db.svg)](https://packagist.org/packages/rasuvaeff/yii3-ab-testing-db)
[![Build](https://img.shields.io/github/actions/workflow/status/rasuvaeff/yii3-ab-testing-db/build.yml?branch=master)](https://github.com/rasuvaeff/yii3-ab-testing-db/actions)
[![Static Analysis](https://img.shields.io/github/actions/workflow/status/rasuvaeff/yii3-ab-testing-db/static-analysis.yml?branch=master&label=static%20analysis)](https://github.com/rasuvaeff/yii3-ab-testing-db/actions)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/yii3-ab-testing-db/php)](https://packagist.org/packages/rasuvaeff/yii3-ab-testing-db)
[![License](https://img.shields.io/packagist/l/rasuvaeff/yii3-ab-testing-db.svg)](LICENSE.md)
[Русская версия](README.ru.md)

Experiments in a database table for
[`rasuvaeff/yii3-ab-testing`](https://github.com/rasuvaeff/yii3-ab-testing): start,
reweight, target and stop a test from the console or from your own admin page,
without a deploy. A second table can keep the variant of every signed-in user on all
their devices.

> Using an AI coding assistant? [llms.txt](llms.txt) contains a compact API reference you can share with the model.
> Projects with the [llm/skills](https://github.com/roxblnfk/skills) Composer plugin also get the package's agent skill in `.agents/skills/` on install.

## Requirements

- PHP 8.3 – 8.6, 64-bit
- `rasuvaeff/ab-testing` ^0.2
- `yiisoft/db` ^2.0, `yiisoft/db-migration` ^2.1 and a driver: SQLite, PostgreSQL,
  MySQL or MariaDB
- in an application, `rasuvaeff/yii3-ab-testing` ^3.1

## Installation

```bash
composer require rasuvaeff/yii3-ab-testing-db
```

Add the migrations and create the tables:

```php
// config/common/params.php
return [
    'yiisoft/db-migration' => [
        'sourceNamespaces' => ['Rasuvaeff\\Yii3AbTestingDb\\Migration'],
    ],
];
```

```bash
./yii migrate:up
```

The package binds `ExperimentProvider`. Remove your own binding of it, if there is one.

## Usage

### From the console

```bash
./yii ab-testing:create checkout '{"control":50,"green":50}' control
./yii ab-testing:enable checkout
./yii ab-testing:reweight checkout '{"control":20,"green":80}'
./yii ab-testing:target checkout '{"type":"attribute","attribute":"device","value":"phone"}'
./yii ab-testing:target checkout everyone
./yii ab-testing:list
./yii ab-testing:disable checkout
./yii ab-testing:update checkout '{"control":50,"green":50}' control 6 --run --by=anna
./yii ab-testing:history checkout
```

| Command | What it does |
|---|---|
| `ab-testing:create <name> <weights> <fallback>` | Leaves a draft. `--run` starts it at once, `--targeting` and `--salt` as in the core |
| `ab-testing:enable <name> [revision]` | Starts the test |
| `ab-testing:disable <name> [revision]` | Everyone sees the fallback variant |
| `ab-testing:reweight <name> <weights> [revision]` | New weights. Whoever has a variant keeps it while its weight is above zero |
| `ab-testing:target <name> <rule> [revision]` | Who takes part; `everyone` removes the rule |
| `ab-testing:update <name> <weights> <fallback> <revision>` | Writes the whole definition anew, as `create` would: `--targeting` and `--salt` that are left out take their defaults, not what the row has, and without `--run` the test is stopped. Repairs a row that is not valid |
| `ab-testing:list` | Every row with its state, revision and salt. A row that is not a valid experiment is shown with the reason, and the command exits with an error. Warns when `share` rules of running tests have one salt and overlap |
| `ab-testing:history <name>` | The last 50 changes, or `--limit`: when, by whom, what the row was after it. A deleted test too |
| `ab-testing:delete <name> [revision]` | Deletes a test that is not running and the kept variants of its participants, both or neither |
| `ab-testing:cleanup <days>` | Deletes the kept variants of tests stopped at least so many days ago. The tests stay |

Every command that changes something takes `--by=<who>` for the history. The package does
not guess: without the option nobody is named.

Every change raises the revision. Give the one you saw, and the command refuses when
somebody has changed the experiment since. Without a revision `enable` and `disable`
are never refused: the switch is one statement that reads nothing. `reweight` and
`target` take the revision they read; when somebody changes the experiment in that
moment, the command is refused like one with an old revision, nothing is overwritten,
and it can be run again.

New weights start a new count in the report: visitors drawn under different weights
cannot be compared.

### From the code

```php
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;

$record = $experiments->create(new Experiment(
    name: 'checkout',
    variants: ['control' => 50, 'green' => 50],
    fallbackVariant: 'control',
    enabled: false, // a draft
));

$record = $experiments->enable('checkout', expectedRevision: $record->revision);
```

| Method of `DbExperimentRepository` | Answer |
|---|---|
| `create($experiment)` | `ExperimentRecord`. Throws `ExperimentAlreadyExistsException` when there is a row with the name; any other failure of the database comes as it is |
| `update($experiment, $expectedRevision)` | Replaces the whole definition, whatever the row holds: this is how a row that is not valid is repaired |
| `enable()`, `disable()` | The switch: one statement that does not read the definition. Without `expectedRevision` it is never refused. For a row that is not valid the answer is an `InvalidExperimentRecord`, and the row is switched all the same |
| `reweight()`, `target()` | Change one thing. Without `expectedRevision` they take the revision they read, and a change made by somebody else in that moment is a conflict |
| `get($name)` | The record, never from the cache. Throws `InvalidExperimentException` with the reason when the row is not valid |
| `list()` | Every row, never from the cache: an `ExperimentRecord`, or an `InvalidExperimentRecord` for a row that is not valid |
| `delete($name)` | Deletes the row, the history stays. Throws `ExperimentRunningException` for a running test. The kept variants are deleted with `DbAssignmentStore::deleteExperiment()` |
| `history($name, $limit)` | `ExperimentChange` objects, the last change first |
| `getDefinitions()` | What the application reads, through the cache: a row is decoded when its test is asked for |
| `getExperiments()` | All of them, without the rows that are not valid |

Every method that changes something takes `?string $actor` as the last parameter.

A change of an experiment that does not exist throws `ExperimentNotFoundException`, an
old revision `RevisionConflictException`. `ExperimentRecord` holds `experiment`,
`state` (`draft`, `running`, `stopped`) and `revision`; `InvalidExperimentRecord` holds
`name`, `reason`, `state` as it is stored, `revision` and `definition`, the texts of the
four columns to repair it from.

### Who changed what

Every change writes a row to `ab_experiment_changes`: the action, who made it, when, and
the state, weights, salt and targeting after it. From an admin page pass the operator:

```php
$experiments->disable('checkout', actor: $user->login);

foreach ($experiments->history('checkout') as $change) {
    printf("%s %s %s\n", $change->changedAt->format('c'), $change->actor ?? '?', $change->action->value);
}
```

The name is cut to 64 characters; control characters and broken UTF-8 are removed. The
history is written after the change and never stands in its way: when it cannot be
written, the change is made and the logger gets an error. The same error tells of a change
whose row could not be read again: the caller gets an exception then, but the change is
made. A logger that throws is ignored. An error in the log is also what happens until
the migration of 4.1 has run. A row changed with SQL leaves no trace. The rows are not
deleted by themselves, with the test neither.

### The end of a test

```bash
./yii ab-testing:disable checkout --by=anna
./yii ab-testing:delete checkout --by=anna
```

Remove the test from the code first: for a deleted one `assign()` throws
`UnknownExperimentException`, `tryAssign()` answers null. After `disable` wait for
`cacheTtl` before you delete: a process with an older definition may still keep a variant.

A new test with the name, weights, salt and targeting of a deleted one is the same
allocation: the old events come into its report. Take another name or another salt.

To keep the definitions and drop only the rows of the participants, run
`./yii ab-testing:cleanup 30` by a schedule. It leaves alone the running tests, the drafts,
the rows that are not valid, and the names that are not in the table.

Do not enable a test again after its rows are cleaned up: participants who kept a variant
through a change of the weights would be drawn anew inside the same allocation. Start a
new one, with another name or salt.

### A row that is not a valid experiment

A row edited by hand, or written by a version of the library that allowed more, may be
no valid experiment. It does not take the others down: the application gets every
experiment but this one. For this one `assign()` of the core throws
`UnknownExperimentException` and `tryAssign()` answers null. The reason is told
elsewhere:

- `./yii ab-testing:list` shows the row with the reason and exits with an error;
- the PSR-3 logger of the application, when one is bound, gets an error when
  a request asks for this experiment;
- `get($name)` throws `InvalidExperimentException`, and `list()` has an
  `InvalidExperimentRecord` in the place of the row.

`disable` and `enable` work on such a row. `reweight` and `target` need the definition
and refuse; `enable` exits with an error, because the experiment still reaches nobody.

To repair it, take what `ab-testing:list` shows and write the whole definition anew:

```bash
./yii ab-testing:update checkout '{"control":50,"green":50}' control 7 \
    --salt=spring-2026 --targeting='{"type":"attribute","attribute":"country","value":"DE"}' --run
```

`update()` in the code does the same, and neither decodes what is in the row. **What you
leave out is lost:** without `--salt` every subject is drawn again, without `--targeting`
everyone takes part, without `--run` the test is stopped. A row
whose name is not a name of an experiment cannot be repaired: `ab-testing:delete` it.

### The same variant on every device

By default a variant is kept in a signed cookie of the browser. To keep it for the
user, bind the store and tell the middleware who is signed in:

```php
// config/common/di/ab-testing.php
use Rasuvaeff\AbTesting\AssignmentStore;
use Rasuvaeff\AbTesting\Web\UserIdProvider;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;

return [
    AssignmentStore::class => DbAssignmentStore::class,
    UserIdProvider::class => CurrentUserId::class, // yours
];
```

It costs a query per experiment on a page and a row per participant, guests included.
Rows do not expire: see [The end of a test](#the-end-of-a-test).

With the param `transferOnSignIn` of `rasuvaeff/yii3-ab-testing` a visitor who signs in
keeps the variants seen as a guest: the middleware calls
`DbAssignmentStore::transfer($guest, $user)`. The rows of the guest become rows of the
user and are deleted; in an experiment where the user has a variant already, that one
stays. A row written for the guest while the transfer runs, by another tab, stays with
the guest: the middleware has forgotten the guest by then, and the user is drawn in that
experiment. `forget($guest)` deletes the row.

On MariaDB 11.6.2 and newer do not ask for a variant for the first time inside a
transaction of yours: when two requests of one subject do it at once, one of them fails
with error 1020, as any write there would.

### Params

| Param | Default | Meaning |
|---|---|---|
| `tablePrefix` | `''` | Put before the names |
| `table` | `ab_experiments` | The definitions |
| `assignmentsTable` | `ab_assignments` | The kept variants |
| `changesTable` | `ab_experiment_changes` | The history of the changes |
| `cacheTtl` | `60` | Seconds in the PSR-16 cache of the application. `0` reads the table on every request |
| `cacheKey` | `null` | Set it when two databases share a cache. Not empty, and none of `{}()/\@:` |

The migrations take the names from here too. A param that is misspelt or of a wrong
type is an error that names it; `null` means "not set". MySQL and MariaDB keep `variants`
and `targeting` in a `TEXT` of 64 KiB: list some thousands of values in a rule, and the
server refuses the row.

A change through the repository or a command drops the cached rows at once, on every
server that shares the cache; a row edited by hand is seen after `cacheTtl`. A cache
that does not answer is not an error: the table is read. A request that has a transaction
open reads the cache and does not fill it: what it sees may be older than the change.

A change made inside a transaction of yours (`$db->transaction()`,
`beginTransaction()`) is different: nobody but you knows when it is committed, and a
page view in between would cache what was true before it. So such a change turns the
cache off for `cacheTtl` seconds: every request reads the table, and the change is
seen with the commit. The price is those uncached reads, also when the transaction is
rolled back. A transaction that stays open for longer than `cacheTtl` after the change
is not covered: the previous state may be cached once more.

### Tables

`ab_experiments`: `name`, `state`, `variants` and `targeting` (JSON as text),
`fallback_variant`, `salt`, `revision`, `created_at`, `updated_at`.
`ab_assignments`: `experiment`, `subject_id`, `variant`, `salt_fingerprint`,
`allocation_id`, `stored_at`.
`ab_experiment_changes`: `id`, `experiment`, `action`, `actor`, `changed_at`, `revision`,
`state`, `variants`, `fallback_variant`, `salt`, `targeting`. Times are UTC text of one form on every server.
The primary keys are `name`, (`experiment`, `subject_id`) with an index of `subject_id`
beside it, and `id` with an index of `experiment`. The migrations are
`M261229000000CreateAbExperiments`, `M261229000001CreateAbAssignments` and
`M261231000000CreateAbExperimentChanges`.

## Security

- The console commands and `DbExperimentRepository` check no rights: put your access
  control before them.
- `ab_assignments` holds user ids. `DbAssignmentStore::forget($subjectId)` deletes the
  rows of one person.
- `actor` in `ab_experiment_changes` is whatever you pass, and nobody checks it. It is
  personal data when it names a person.
- Values are bound parameters; table names are checked when they are read from the
  params.

## Examples

See [examples/](examples/README.md).

## Development

```bash
make install
make build
make cs-fix
make psalm
make test
make mutation
make release-check
```

Tests run on SQLite. Give `AB_TESTING_DB_DSN`, `AB_TESTING_DB_USER` and
`AB_TESTING_DB_PASSWORD` to run them on a server; they drop and create their tables
there.

## License

BSD-3-Clause. See [LICENSE.md](LICENSE.md).
