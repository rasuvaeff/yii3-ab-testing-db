---
name: rasuvaeff-yii3-ab-testing-db
description: >-
  Keep A/B experiments in a database with rasuvaeff/yii3-ab-testing-db — the
  ab-testing:* console commands, DbExperimentRepository, DbAssignmentStore,
  ExperimentRecord, revisions and the migrations. Use when starting, reweighting,
  targeting or stopping a test without a deploy, building an admin page for
  experiments, keeping a variant for a signed-in user on every device, or debugging
  "Duplicate key", a revision conflict, an experiment that became unknown, a row that
  is not valid or a change that is not seen in a project that has this package
  installed.
---

# rasuvaeff/yii3-ab-testing-db

Experiments in the table `ab_experiments`, kept variants in `ab_assignments`, the history
of changes in `ab_experiment_changes`. The API
with examples is in `vendor/rasuvaeff/yii3-ab-testing-db/llms.txt`; experiments and
targeting rules are described in the skill `rasuvaeff-ab-testing`.

## Set up

1. Add `Rasuvaeff\Yii3AbTestingDb\Migration` to
   `params['yiisoft/db-migration']['sourceNamespaces']`, run `./yii migrate:up`.
2. Remove the application's binding of `ExperimentProvider` and the `experiments`
   param: the package binds the provider.
3. Only when a signed-in user must have one variant on all devices: bind
   `Rasuvaeff\AbTesting\AssignmentStore::class => DbAssignmentStore::class` and a
   `Rasuvaeff\AbTesting\Web\UserIdProvider`. With `transferOnSignIn` of
   `rasuvaeff/yii3-ab-testing` the rows of the guest become rows of the user on sign-in.

## Change an experiment

| Want | Do |
|---|---|
| From a terminal | `./yii ab-testing:create`, `enable`, `reweight`, `target`, `disable`, `update`, `list`, `history`, `delete`, `cleanup`; `--by=<who>` names the operator in the history |
| From an admin page | `DbExperimentRepository`, with the revision the operator saw; show `RevisionConflictException` as "somebody has changed it". `list()` has an `InvalidExperimentRecord` for a row that is not valid: show it with its `reason` |
| Know who did it | Pass `actor:` as the last argument of every changing method, the login of the operator and not a text from the request; `history()` shows it |
| End it | Out of the code, `disable`, wait for `cacheTtl`, `delete`. A test that replaces it takes a new name or salt, or the old events are in its report |
| Drop old rows of participants | `ab-testing:cleanup <days>` by a schedule |
| In a release | A migration that calls `DbExperimentRepository::create()` |
| Stop it now | `disable` without a revision: it is never refused, also on a row that is not valid |
| Inside a transaction of your own | Works; the cache is off for `cacheTtl` seconds after it, because only you know when it is committed |

New weights start a new count in the report. To keep the count, leave the weights
alone until the test is over.

`update` writes the whole definition anew: `--targeting`, `--salt` and `--run` that are
left out take their defaults, not what the row has. `ab-testing:list` shows what the row
has.

## Symptoms

| Symptom | Cause |
|---|---|
| `Duplicate key` of `yiisoft/config` | `ExperimentProvider` is bound by another package too |
| A change is not seen for a minute | The row was edited with SQL, or the servers do not share the cache |
| `UnknownExperimentException` for an experiment that is in the table, an error "is not a valid experiment and is left out" in the log | The row is not valid: edited by hand, or stored by an older version. `./yii ab-testing:list` tells why; `./yii ab-testing:update <name> <weights> <fallback> <revision>` or `DbExperimentRepository::update()` writes it anew: copy `--salt` and `--targeting` from the list, or every subject is drawn again and everyone takes part. The other experiments are not affected |
| `InvalidExperimentException` from `reweight`, `target` or `get()` | The same row: these read the definition. `disable` and `enable` do not, and work |
| `RevisionConflictException` from `reweight` or `target` without a revision | Somebody changed the experiment in the same moment; nothing was overwritten, run it again |
| The table is read on every request for a minute | A change was made inside a transaction: the cache is off for `cacheTtl` seconds |
| `Param "…cacheKey" must not be empty or hold any of {}()/\@:` | PSR-16 reserves these characters: choose another key |
| `the change is not in its history` in the log | The migration `M261231000000CreateAbExperimentChanges` has not run, or `changesTable` names another table. The change itself is made |
| `do not exclude each other` in `ab-testing:list` | Running tests have `share` rules with one salt and ranges that overlap: fix a range, or give one another salt when they may meet |
| `migrate:up` finds nothing | The namespace is missing in `sourceNamespaces` |

## Never

- SQL that changes `ab_experiments`: no check, no revision, no cache reset. A row
  whose name is not a name of an experiment is deleted with `ab-testing:delete`.
- The commands or the repository without access control in front.
- An email as the subject id: it stays in `ab_assignments` until `forget()`.
