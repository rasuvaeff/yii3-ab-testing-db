<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Exception;

use RuntimeException;

/**
 * A running experiment is not deleted: stop it first.
 *
 * @api
 */
final class ExperimentRunningException extends RuntimeException {}
