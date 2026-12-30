# Upgrade guide

## 3.x → 4.0

4.0 is new code on `rasuvaeff/ab-testing` with a new schema: one migration creates
`ab_experiments`, one `ab_assignments`, and those of 3.x are gone. There is no data
migration. End the running experiments, drop or rename the two old tables, delete the
rows of `Rasuvaeff\Yii3AbTestingDb\Migration` from the migration history, run
`./yii migrate:up`, and create the experiments again with `./yii ab-testing:create`:
the draw and the format of targeting are new, so old rows would not mean the same.
Replace the classes in the code by the README, and require `rasuvaeff/yii3-ab-testing`
^3.0.

An application that needs none of this stays on `^3`.
