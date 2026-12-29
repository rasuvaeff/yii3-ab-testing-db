<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Internal;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Rasuvaeff\AbTesting\Exception\InvalidExperimentException;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\AbTesting\Targeting\TargetingRule;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;

/**
 * An experiment as a row of the table and back.
 *
 * @internal
 */
final readonly class ExperimentRow
{
    public const string DATE_FORMAT = 'Y-m-d H:i:s.u';

    /** 1.0 must not come back as 1: they are different values for targeting. */
    public const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(private RuleParser $rules) {}

    /**
     * @return array{state: string, variants: string, fallback_variant: string, salt: string, targeting: ?string}
     */
    public function encode(Experiment $experiment, ExperimentState $state): array
    {
        return [
            'state' => $state->value,
            'variants' => json_encode($experiment->variants, self::JSON_FLAGS),
            'fallback_variant' => $experiment->fallbackVariant,
            'salt' => $experiment->salt,
            'targeting' => $experiment->targeting instanceof TargetingRule
                ? json_encode($experiment->targeting->toArray(), self::JSON_FLAGS)
                : null,
        ];
    }

    /**
     * @param array<array-key, mixed> $row untrusted: the table can be edited by hand
     *
     * @throws InvalidExperimentException
     */
    public function decode(array $row): ExperimentRecord
    {
        try {
            $state = ExperimentState::tryFrom(self::text($row, 'state')) ?? throw self::invalid('state');

            return new ExperimentRecord(
                experiment: new Experiment(
                    name: self::text($row, 'name'),
                    variants: self::json($row, 'variants'),
                    fallbackVariant: self::text($row, 'fallback_variant'),
                    enabled: $state === ExperimentState::Running,
                    salt: self::text($row, 'salt'),
                    targeting: isset($row['targeting']) ? $this->rules->parse(self::json($row, 'targeting')) : null,
                ),
                state: $state,
                revision: self::revision($row),
                createdAt: self::date($row, 'created_at'),
                updatedAt: self::date($row, 'updated_at'),
            );
        } catch (InvalidArgumentException $failure) {
            throw new InvalidExperimentException(
                message: sprintf(
                    'Invalid row "%s" in the table of experiments: %s',
                    isset($row['name']) && \is_string($row['name']) ? $row['name'] : '',
                    $failure->getMessage(),
                ),
                previous: $failure,
            );
        }
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        return isset($row[$column]) && \is_string($row[$column]) ? $row[$column] : throw self::invalid($column);
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return array<array-key, mixed>
     */
    private static function json(array $row, string $column): array
    {
        /** @var mixed $value */
        $value = json_decode(self::text($row, $column), associative: true);

        return \is_array($value) ? $value : throw self::invalid($column);
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function revision(array $row): int
    {
        // a connection may be set up to return numbers as text
        return isset($row['revision']) && \is_numeric($row['revision'])
            ? (int) $row['revision']
            : throw self::invalid('revision');
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function date(array $row, string $column): DateTimeImmutable
    {
        return DateTimeImmutable::createFromFormat(self::DATE_FORMAT, self::text($row, $column), new DateTimeZone('UTC'))
            ?: throw self::invalid($column);
    }

    private static function invalid(string $column): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('column "%s" cannot be read', $column));
    }
}
