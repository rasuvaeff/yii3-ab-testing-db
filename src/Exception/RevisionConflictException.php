<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Exception;

use RuntimeException;

/**
 * Someone has changed the experiment since it was read.
 *
 * @api
 */
final class RevisionConflictException extends RuntimeException {}
