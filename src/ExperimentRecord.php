<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

use DateTimeImmutable;
use Rasuvaeff\AbTesting\Experiment;

/**
 * An experiment as it is stored.
 *
 * @api
 */
final readonly class ExperimentRecord
{
    /**
     * @param int $revision grows with every change; give it back to the repository so that a
     *     change made in between is not overwritten
     */
    public function __construct(
        public Experiment $experiment,
        public ExperimentState $state,
        public int $revision,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {}
}
