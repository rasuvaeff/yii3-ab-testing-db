<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

use DateTimeImmutable;

/**
 * One change of an experiment, with the row as it was right after it, or right before it
 * was deleted.
 *
 * @api
 */
final readonly class ExperimentChange
{
    /**
     * @param ?string $actor what the caller said, null when nobody was named
     * @param string $state the column as it was stored
     * @param array{variants: ?string, fallback_variant: ?string, salt: ?string, targeting: ?string} $definition
     *     the columns as they were stored: a rule the application no longer has is still shown
     */
    public function __construct(
        public string $experiment,
        public ExperimentChangeAction $action,
        public ?string $actor,
        public DateTimeImmutable $changedAt,
        public int $revision,
        public string $state,
        public array $definition,
    ) {}
}
