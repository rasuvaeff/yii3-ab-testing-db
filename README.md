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
- `rasuvaeff/ab-testing` ^0.1
- `yiisoft/db` ^2.0, `yiisoft/db-migration` ^2.1 and a driver: SQLite, PostgreSQL,
  MySQL or MariaDB
- in an application, `rasuvaeff/yii3-ab-testing` ^3.0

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
```

| Command | What it does |
|---|---|
| `ab-testing:create <name> <weights> <fallback>` | Leaves a draft. `--run` starts it at once, `--targeting` and `--salt` as in the core |
| `ab-testing:enable <name> [revision]` | Starts the test |
| `ab-testing:disable <name> [revision]` | Everyone sees the fallback variant |
| `ab-testing:reweight <name> <weights> [revision]` | New weights. Whoever has a variant keeps it while its weight is above zero |
| `ab-testing:target <name> <rule> [revision]` | Who takes part; `everyone` removes the rule |
| `ab-testing:list` | All experiments |

Every change raises the revision. Give the one you saw, and the command refuses when
somebody has changed the experiment since.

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
| `create($experiment)` | `ExperimentRecord`. Throws `ExperimentAlreadyExistsException` |
| `update($experiment, $expectedRevision)` | Replaces the whole definition |
| `enable()`, `disable()`, `reweight()`, `target()` | Change one thing. Without `expectedRevision` the change applies to whatever is there |
| `get($name)`, `list()` | Records, never from the cache |
| `getExperiments()` | What the application reads, through the cache |

A change of an experiment that does not exist throws `ExperimentNotFoundException`, an
old revision `RevisionConflictException`. `ExperimentRecord` holds `experiment`,
`state` (`draft`, `running`, `stopped`) and `revision`.

### The same variant on every device

By default a variant is kept in a signed cookie of the browser. To keep it for the
user, bind the store and tell the middleware who is signed in:

```php
// config/common/di/ab-testing.php
use Rasuvaeff\AbTesting\Storage\AssignmentStore;
use Rasuvaeff\AbTesting\Web\UserIdProvider;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;

return [
    AssignmentStore::class => DbAssignmentStore::class,
    UserIdProvider::class => CurrentUserId::class, // yours
];
```

It costs a query per experiment on a page and a row per participant, guests included.
Rows do not expire: call `deleteExperiment($name)` when a test is over.

### Params

| Param | Default | Meaning |
|---|---|---|
| `table_prefix` | `''` | Put before both names |
| `table` | `ab_experiments` | The definitions |
| `assignments_table` | `ab_assignments` | The kept variants |
| `cache_ttl` | `60` | Seconds in the PSR-16 cache of the application. `0` reads the table on every request |
| `cache_key` | `null` | Set it when two databases share a cache |

The migrations take the names from here too. A change through the repository or a
command drops the cached rows at once, on every server that shares the cache; a row
edited by hand is seen after `cache_ttl`. A cache that does not answer is not an error:
the table is read.

### Tables

`ab_experiments`: `name`, `state`, `variants` and `targeting` (JSON as text),
`fallback_variant`, `salt`, `revision`, `created_at`, `updated_at`.
`ab_assignments`: `experiment`, `subject_id`, `variant`, `salt_fingerprint`,
`allocation_id`, `stored_at`. Times are UTC text of one form on every server.
The migrations are `M261229000000CreateAbExperiments` and
`M261229000001CreateAbAssignments`.

A row that is edited by hand and is not valid throws `InvalidExperimentException`: a
test that quietly runs on other weights is worse.

## Security

- The console commands and `DbExperimentRepository` check no rights: put your access
  control before them.
- `ab_assignments` holds user ids. `DbAssignmentStore::forget($subjectId)` deletes the
  rows of one person.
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
