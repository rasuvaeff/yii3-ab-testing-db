<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Internal;

use Rasuvaeff\AbTesting\Targeting\TargetingRule;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;

/**
 * Running experiments whose `share` rules have one salt and let the same subjects in. One
 * salt is taken to exclude each other, so this is most likely a mistake.
 *
 * Only a rule every participant has to match is looked at: at the top, or inside `and`.
 *
 * @internal
 */
final readonly class ShareOverlaps
{
    /**
     * @param list<ExperimentRecord|InvalidExperimentRecord> $records
     *
     * @return list<array{first: string, second: string, salt: string, from: int, to: int}>
     */
    public static function find(array $records): array
    {
        $running = [];

        foreach ($records as $record) {
            if ($record instanceof ExperimentRecord
                && $record->state === ExperimentState::Running
                && $record->experiment->targeting instanceof TargetingRule
            ) {
                $running[] = [$record->experiment->name, self::ranges($record->experiment->targeting->toArray())];
            }
        }

        $overlaps = [];

        foreach ($running as $index => [$first, $ranges]) {
            foreach (\array_slice($running, $index + 1) as [$second, $others]) {
                foreach ($ranges as [$salt, $from, $to]) {
                    foreach ($others as [$otherSalt, $otherFrom, $otherTo]) {
                        $start = max($from, $otherFrom);
                        $end = min($to, $otherTo);

                        if ($salt === $otherSalt && $start < $end) {
                            $overlaps[] = ['first' => $first, 'second' => $second, 'salt' => $salt, 'from' => $start, 'to' => $end];
                        }
                    }
                }
            }
        }

        return $overlaps;
    }

    /**
     * @param array<array-key, mixed> $rule
     *
     * @return list<array{string, int, int}>
     */
    private static function ranges(array $rule): array
    {
        if ($rule['type'] === 'share') {
            /** @var array{salt: string, from: int, to: int} $rule */
            return [[$rule['salt'], $rule['from'], $rule['to']]];
        }

        if ($rule['type'] !== 'and') {
            return [];
        }

        /** @var array{rules: list<array<array-key, mixed>>} $rule */
        return array_merge(...array_map(self::ranges(...), $rule['rules']));
    }
}
