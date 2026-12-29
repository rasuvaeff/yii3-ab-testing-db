# AGENTS.md — yii3-ab-testing-db

Guidance for AI agents working on this package. Read before changing code.

## What this is

Database side of the A/B testing family for Yii3, namespace
`Rasuvaeff\Yii3AbTestingDb`. `DbExperimentRepository` reads and changes the definitions
and is the `ExperimentProvider`; `DbAssignmentStore` keeps the variant of a subject;
`Console\*` are the operator's commands over the repository.

What an experiment is and which definition is valid is decided in
`rasuvaeff/ab-testing`; the wiring of the core is in `rasuvaeff/yii3-ab-testing`.

## Golden rules

1. **Verification is mandatory.** Never claim "done" without a fresh green
   `composer build`. "Should work" does not count.
2. **No suppressions.** No `@psalm-suppress`, no baseline. Fix the root cause.
3. **What comes out of the table equals what went in.** `allocation_id` is a hash of the
   definition: a weight, a rule or a salt that changes on the way through a server
   would silently start a new count in the report. `Internal\ExperimentRow` is the only
   place that encodes and decodes a row, and a property test holds it on every server.
4. **Preserve the public contract.** Update README + tests with any API change.

## Commands

No PHP/Composer on the host — run in Docker via the `composer:2` image.

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer psalm
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Or with Make:

```bash
make build
make cs-fix
make psalm
make test
make test-coverage
make mutation
make release-check
```

`composer.lock` is gitignored (library).
`make test-coverage` and `make mutation` bootstrap `pcov` inside the
`composer:2` container because the base image has no coverage driver.

## Invariants & gotchas

- **JSON is stored as text.** A JSON column reorders keys on one server and turns `1.0`
  into `1` on another.
- **No literal `DEFAULT` on a `TEXT` column.** MySQL refuses it (error 1101), SQLite and
  PostgreSQL do not.
- `subject_id` is `varbinary` on MySQL and MariaDB: their collations ignore case and
  accents, and two subjects would share a variant.
- `create()` runs its insert in a transaction, a savepoint inside the caller's one:
  PostgreSQL refuses everything after a failed statement.
- A write is guarded by the revision in its `WHERE`, not by a lock.
- The cache holds rows, not objects: an update of the library must find nothing it
  cannot read. A cache that fails is never an error.
- `DbAssignmentStore` is not bound to `AssignmentStore`: a row per visitor is the
  application's decision.
- Migrations read the table names from the same params as the services. They are
  registered by namespace, and `ConfigWiringTest` runs that recipe.
- Database tests drop their tables: run them only against a server of your own
  (`AB_TESTING_DB_DSN`), never a shared one.
- Code: `declare(strict_types=1)`, `final readonly class`, `#[\Override]`,
  explicit types.
- `examples/` is part of the public contract: keep scripts runnable and update
  `examples/README.md` when example usage changes.
- **CI workflows are SHA-pinned.** Every `uses:` in `.github/workflows/*.yml`
  references a 40-char commit SHA with a `# vN` trailing comment
  (e.g. `actions/checkout@<sha> # v4`). Never revert to floating `@vN` tags.
  Updates go through Dependabot, which bumps the SHA and preserves the comment.
  Workflows also carry `permissions: { contents: read }` at workflow level and
  `persist-credentials: false` on every `actions/checkout` step. Verify with
  `zizmor --persona=auditor .github/` — must report no `unpinned-uses`,
  `excessive-permissions`, or `artipacked` findings.

## When you finish

- Update `README.md` **and `README.ru.md`** (both languages, same commit), and
  `examples/`, `llms.txt` and `resources/skills/` if usage changed; update
  `CHANGELOG.md` when releasing.
- Re-run `composer build`; if the change affects the public API or release
  process, also run `make release-check`. Paste the output.
