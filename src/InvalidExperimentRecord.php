<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

/**
 * A row of the table that is not a valid experiment: it was edited by hand, or written
 * by a version that allowed more. The application does not get such an experiment.
 * {@see DbExperimentRepository::update()} replaces the row, and the switch still works.
 *
 * @api
 */
final readonly class InvalidExperimentRecord
{
    /**
     * @param string $name empty when even the name cannot be read
     * @param string $reason what is wrong, for the operator
     * @param string $state the column as it is stored, which may be no state at all
     * @param int $revision what `update()` takes; 0 when it cannot be read
     * @param array{variants: ?string, fallback_variant: ?string, salt: ?string, targeting: ?string} $definition
     *     the columns as they are stored, null when there is no text: what to repair the row from
     */
    public function __construct(
        public string $name,
        public string $reason,
        public string $state,
        public int $revision,
        public array $definition,
    ) {}
}
