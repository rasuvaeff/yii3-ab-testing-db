<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Exception;

use RuntimeException;

/**
 * There is no experiment with this name in the table.
 *
 * @api
 */
final class ExperimentNotFoundException extends RuntimeException {}
