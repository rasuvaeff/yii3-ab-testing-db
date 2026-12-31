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
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;
use Throwable;

/**
 * An experiment as a row of the table and back.
 *
 * @internal
 */
final readonly class ExperimentRow
{
    public const string DATE_FORMAT = 'Y-m-d H:i:s.u';

    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

    public function __construct(private RuleParser $rules) {}

    /**
     * The definition; the state is the business of the repository.
     *
     * @return array{variants: string, fallback_variant: string, salt: string, targeting: ?string}
     *
     * @throws InvalidExperimentException when the targeting would not be read back
     */
    public function encode(Experiment $experiment): array
    {
        $this->assertReadable($experiment);

        return [
            'variants' => self::json($experiment->variants),
            'fallback_variant' => $experiment->fallbackVariant,
            'salt' => $experiment->salt,
            'targeting' => $experiment->targeting instanceof TargetingRule
                ? self::json($experiment->targeting->toArray())
                : null,
        ];
    }

    /**
     * @param array<array-key, mixed> $row untrusted: the table can be edited by hand
     */
    public function read(array $row): ExperimentRecord|InvalidExperimentRecord
    {
        try {
            $state = self::state($row) ?? throw self::unreadable('state');

            return new ExperimentRecord(
                experiment: new Experiment(
                    name: self::text($row, 'name'),
                    variants: self::decoded($row, 'variants'),
                    fallbackVariant: self::text($row, 'fallback_variant'),
                    enabled: $state === ExperimentState::Running,
                    salt: self::text($row, 'salt'),
                    targeting: isset($row['targeting']) ? $this->rules->parse(self::decoded($row, 'targeting')) : null,
                ),
                state: $state,
                revision: self::number($row),
                createdAt: self::time($row, 'created_at'),
                updatedAt: self::time($row, 'updated_at'),
            );
        } catch (Throwable $failure) {
            // a rule of the application may fail in any way, and one row must not take the others down
            return new InvalidExperimentRecord(
                name: isset($row['name']) && \is_string($row['name']) ? $row['name'] : '',
                reason: $failure->getMessage(),
                state: isset($row['state']) && \is_string($row['state']) ? $row['state'] : '',
                revision: self::revision($row) ?? 0,
                definition: [
                    'variants' => self::stored($row, 'variants'),
                    'fallback_variant' => self::stored($row, 'fallback_variant'),
                    'salt' => self::stored($row, 'salt'),
                    'targeting' => self::stored($row, 'targeting'),
                ],
            );
        }
    }

    /**
     * A rule whose decoder this repository does not have, or one that is nested too deep,
     * would be written and then be no experiment any more.
     */
    private function assertReadable(Experiment $experiment): void
    {
        if (!$experiment->targeting instanceof TargetingRule) {
            return;
        }

        try {
            /** @var array<array-key, mixed> $record */
            $record = json_decode(self::json($experiment->targeting->toArray()), associative: true);
            $this->rules->parse($record);
        } catch (Throwable $failure) {
            throw new InvalidExperimentException(
                message: sprintf('Targeting of experiment "%s" cannot be read back: %s', $experiment->name, $failure->getMessage()),
                previous: $failure,
            );
        }
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function stored(array $row, string $column): ?string
    {
        return isset($row[$column]) && \is_string($row[$column]) ? $row[$column] : null;
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @throws InvalidExperimentException
     */
    public function decode(array $row): ExperimentRecord
    {
        $record = $this->read($row);

        return $record instanceof ExperimentRecord ? $record : throw new InvalidExperimentException(
            sprintf('Invalid row "%s" in the table of experiments: %s', $record->name, $record->reason),
        );
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function state(array $row): ?ExperimentState
    {
        return isset($row['state']) && \is_string($row['state']) ? ExperimentState::tryFrom($row['state']) : null;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function revision(array $row): ?int
    {
        // a connection may be set up to return numbers as text
        return isset($row['revision']) && \is_numeric($row['revision']) ? (int) $row['revision'] : null;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    public static function date(array $row, string $column): ?DateTimeImmutable
    {
        return isset($row[$column]) && \is_string($row[$column])
            ? DateTimeImmutable::createFromFormat(self::DATE_FORMAT, $row[$column], new DateTimeZone('UTC')) ?: null
            : null;
    }

    /**
     * The revision this package has written.
     *
     * @param array<array-key, mixed> $row
     */
    public static function number(array $row): int
    {
        return self::revision($row) ?? throw self::unreadable('revision');
    }

    /**
     * A time this package has written.
     *
     * @param array<array-key, mixed> $row
     */
    public static function time(array $row, string $column): DateTimeImmutable
    {
        return self::date($row, $column) ?? throw self::unreadable($column);
    }

    /**
     * JSON that reads back as the very same values. Not `json_encode()` alone: that one
     * prints a float by the `serialize_precision` of the running process, and 1.0 as 1.
     */
    public static function json(mixed $value): string
    {
        if (\is_float($value) && is_finite($value)) {
            return self::float($value);
        }

        if (!\is_array($value)) {
            return json_encode($value, self::JSON_FLAGS);
        }

        if (array_is_list($value)) {
            return '[' . implode(',', array_map(self::json(...), $value)) . ']';
        }

        $members = [];

        /** @var mixed $member */
        foreach ($value as $key => $member) {
            $members[] = json_encode((string) $key, self::JSON_FLAGS) . ':' . self::json($member);
        }

        return '{' . implode(',', $members) . '}';
    }

    /**
     * The shortest of the texts that read back as this number, with a mark of a float:
     * 1.0 is not 1 for targeting.
     */
    private static function float(float $value): string
    {
        $text = '';

        foreach ([15, 16, 17] as $digits) {
            $text = sprintf('%.' . $digits . 'H', $value);

            if ((float) $text === $value) {
                break;
            }
        }

        return strpbrk($text, '.E') === false ? $text . '.0' : $text;
    }

    /**
     * @param array<array-key, mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        return isset($row[$column]) && \is_string($row[$column]) ? $row[$column] : throw self::unreadable($column);
    }

    /**
     * @param array<array-key, mixed> $row
     *
     * @return array<array-key, mixed>
     */
    private static function decoded(array $row, string $column): array
    {
        /** @var mixed $value */
        $value = json_decode(self::text($row, $column), associative: true);

        return \is_array($value) ? $value : throw self::unreadable($column);
    }

    private static function unreadable(string $column): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf('column "%s" cannot be read', $column));
    }
}
