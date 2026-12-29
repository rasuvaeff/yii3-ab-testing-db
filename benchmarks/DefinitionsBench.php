<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Benchmarks;

use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Rasuvaeff\Yii3AbTestingDb\Internal\ExperimentRow;
use Testo\Bench;

/**
 * What every request pays for twenty experiments that come out of the cache as rows,
 * next to getting them as ready objects.
 */
final class DefinitionsBench
{
    #[Bench(callables: ['rows' => [self::class, 'rows']], calls: 200, iterations: 10)]
    public static function objects(): int
    {
        static $serialized = null;
        $serialized ??= serialize(array_map(self::experiment(...), range(1, 20)));

        return \count((array) unserialize($serialized));
    }

    public static function rows(): int
    {
        static $serialized = null;
        $row = new ExperimentRow(new RuleParser());
        $serialized ??= serialize(array_map(static fn(int $number): array => [
            'name' => 'experiment-' . $number,
            ...$row->encode(self::experiment($number), ExperimentState::Running),
            'revision' => 1,
            'created_at' => '2026-12-29 12:00:00.000000',
            'updated_at' => '2026-12-29 12:00:00.000000',
        ], range(1, 20)));

        /** @var list<array<string, mixed>> $rows */
        $rows = unserialize($serialized);

        return \count(array_map($row->decode(...), $rows));
    }

    private static function experiment(int $number): Experiment
    {
        return new Experiment(
            name: 'experiment-' . $number,
            variants: ['control' => 50, 'green' => 50],
            fallbackVariant: 'control',
            targeting: (new RuleParser())->parse(['type' => 'in', 'attribute' => 'country', 'values' => ['DE', 'AT', 'CH']]),
        );
    }
}
