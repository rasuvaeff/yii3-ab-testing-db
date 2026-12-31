<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests\Support;

use Closure;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\Targeting\RuleDecoder;
use Rasuvaeff\AbTesting\Targeting\TargetingRule;

/**
 * A rule of the application.
 */
final readonly class WeekendRule implements RuleDecoder, TargetingRule
{
    #[\Override]
    public function type(): string
    {
        return 'weekend';
    }

    #[\Override]
    public function decode(array $record, Closure $parse): TargetingRule
    {
        return $this;
    }

    #[\Override]
    public function matches(AssignmentContext $context, ?string $subjectId): bool
    {
        return \in_array($context->getAttributes()['weekday'] ?? null, [6, 7], strict: true);
    }

    #[\Override]
    public function toArray(): array
    {
        return ['type' => 'weekend'];
    }
}
