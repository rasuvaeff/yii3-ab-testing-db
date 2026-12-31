<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use DateTimeImmutable;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\AndRule;
use Rasuvaeff\AbTesting\Targeting\AttributeRule;
use Rasuvaeff\AbTesting\Targeting\NotRule;
use Rasuvaeff\AbTesting\Targeting\OrRule;
use Rasuvaeff\AbTesting\Targeting\ShareRule;
use Rasuvaeff\AbTesting\Targeting\TargetingRule;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Rasuvaeff\Yii3AbTestingDb\Internal\ShareOverlaps;
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Test;

#[Test]
#[Covers(ShareOverlaps::class)]
final class ShareOverlapsTest
{
    #[DataProvider('pairsProvider')]
    public function findsTheSlotsTwoExperimentsShare(?TargetingRule $first, ?TargetingRule $second, array $shared): void
    {
        $found = ShareOverlaps::find([self::record('price', $first), self::record('button', $second)]);

        Assert::same($found, array_map(
            static fn(array $range): array => ['first' => 'price', 'second' => 'button', 'salt' => 'page', 'from' => $range[0], 'to' => $range[1]],
            $shared,
        ));
    }

    public static function pairsProvider(): iterable
    {
        $phone = new AttributeRule('device', 'phone');
        $lower = new ShareRule('page', 0, 5000);

        yield 'next to each other' => [$lower, new ShareRule('page', 5000, 10_000), []];
        yield 'one slot' => [$lower, new ShareRule('page', 4999, 10_000), [[4999, 5000]]];
        yield 'one inside the other' => [$lower, new ShareRule('page', 1000, 2000), [[1000, 2000]]];
        yield 'the other way round' => [new ShareRule('page', 4000, 10_000), $lower, [[4000, 5000]]];
        yield 'another salt' => [$lower, new ShareRule('search', 0, 5000), []];
        yield 'inside and' => [
            new AndRule([$phone, new AndRule([$lower])]),
            new AndRule([new ShareRule('page', 4000, 10_000), $phone]),
            [[4000, 5000]],
        ];
        yield 'two ranges of one experiment are its own business' => [new AndRule([$lower, new ShareRule('page', 0, 1000)]), null, []];
        yield 'not every participant has to match' => [$lower, new OrRule([$phone, $lower]), []];
        yield 'those outside' => [$lower, new NotRule($lower), []];
        yield 'no share' => [$phone, null, []];
    }

    public function looksAtEveryPairOfRunningExperiments(): void
    {
        $rule = new ShareRule('page', 0, 100);
        $found = ShareOverlaps::find([
            self::record('stopped', $rule, ExperimentState::Stopped),
            self::record('draft', $rule, ExperimentState::Draft),
            new InvalidExperimentRecord('broken', 'why', 'running', 1, ['variants' => null, 'fallback_variant' => null, 'salt' => null, 'targeting' => null]),
            self::record('a', $rule),
            self::record('open', null),
            self::record('b', $rule),
            self::record('c', $rule),
        ]);

        Assert::same(
            array_map(static fn(array $overlap): string => $overlap['first'] . '+' . $overlap['second'], $found),
            ['a+b', 'a+c', 'b+c'],
        );
    }

    private static function record(string $name, ?TargetingRule $targeting, ExperimentState $state = ExperimentState::Running): ExperimentRecord
    {
        $now = new DateTimeImmutable();

        return new ExperimentRecord(
            experiment: new Experiment(name: $name, variants: ['a' => 1], fallbackVariant: 'a', targeting: $targeting),
            state: $state,
            revision: 1,
            createdAt: $now,
            updatedAt: $now,
        );
    }
}
