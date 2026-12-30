<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

/**
 * Only a running experiment is enabled. The other two differ for the person who
 * looks at the list: has anyone taken part or not.
 *
 * @api
 */
enum ExperimentState: string
{
    case Draft = 'draft';
    case Running = 'running';
    case Stopped = 'stopped';
}
