<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Exception;

use RuntimeException;

/**
 * There is an experiment with this name already.
 *
 * @api
 */
final class ExperimentAlreadyExistsException extends RuntimeException {}
