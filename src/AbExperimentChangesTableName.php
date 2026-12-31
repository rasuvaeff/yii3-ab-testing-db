<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

use InvalidArgumentException;

/**
 * Name of the table of the changes made to experiments. A type of its own, because a migration takes its
 * arguments from the container by type: the migration and the code that uses the
 * table cannot disagree.
 *
 * @api
 */
final readonly class AbExperimentChangesTableName
{
    /** @var non-empty-string */
    public string $value;

    public function __construct(string $value = 'ab_experiment_changes')
    {
        if (preg_match('/^[A-Za-z_]\w*(\.[A-Za-z_]\w*)?\z/', $value) !== 1 || $value === '') {
            throw new InvalidArgumentException(sprintf('Invalid table name "%s"', $value));
        }

        $this->value = $value;
    }
}
