<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

/**
 * What was done to an experiment.
 *
 * @api
 */
enum ExperimentChangeAction: string
{
    case Created = 'created';
    case Updated = 'updated';
    case Enabled = 'enabled';
    case Disabled = 'disabled';
    case Reweighted = 'reweighted';
    case Targeted = 'targeted';
    case Deleted = 'deleted';
}
