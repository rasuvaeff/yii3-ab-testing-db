---
name: rasuvaeff-yii3-ab-testing-db
description: >-
  Keep A/B experiments in a database with rasuvaeff/yii3-ab-testing-db — the
  ab-testing:* console commands, DbExperimentRepository, DbAssignmentStore,
  ExperimentRecord, revisions and the migrations. Use when starting, reweighting,
  targeting or stopping a test without a deploy, building an admin page for
  experiments, keeping a variant for a signed-in user on every device, or debugging
  "Duplicate key", a revision conflict or a change that is not seen in a project that
  has this package installed.
---

# rasuvaeff/yii3-ab-testing-db

Experiments in the table `ab_experiments`, kept variants in `ab_assignments`. The API
with examples is in `vendor/rasuvaeff/yii3-ab-testing-db/llms.txt`; experiments and
targeting rules are described in the skill `rasuvaeff-ab-testing`.

## Set up

1. Add `Rasuvaeff\Yii3AbTestingDb\Migration` to
   `params['yiisoft/db-migration']['sourceNamespaces']`, run `./yii migrate:up`.
2. Remove the application's binding of `ExperimentProvider` and the `experiments`
   param: the package binds the provider.
3. Only when a signed-in user must have one variant on all devices: bind
   `AssignmentStore::class => DbAssignmentStore::class` and a `UserIdProvider`.

## Change an experiment

| Want | Do |
|---|---|
| From a terminal | `./yii ab-testing:create`, `enable`, `reweight`, `target`, `disable`, `list` |
| From an admin page | `DbExperimentRepository`, with the revision the operator saw; show `RevisionConflictException` as "somebody has changed it" |
| In a release | A migration that calls `DbExperimentRepository::create()` |

New weights start a new count in the report. To keep the count, leave the weights
alone until the test is over.

## Symptoms

| Symptom | Cause |
|---|---|
| `Duplicate key` of `yiisoft/config` | `ExperimentProvider` is bound by another package too |
| A change is not seen for a minute | The row was edited with SQL, or the servers do not share the cache |
| `InvalidExperimentException` on every page | A row edited by hand is not valid: fix it through the repository |
| `migrate:up` finds nothing | The namespace is missing in `sourceNamespaces` |

## Never

- SQL against `ab_experiments`: no check, no revision, no cache reset.
- The commands or the repository without access control in front.
- An email as the subject id: it stays in `ab_assignments` until `forget()`.
