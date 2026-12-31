<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Internal;

use InvalidArgumentException;
use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentChangesTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;

/**
 * The params of this package. A misspelt key or a wrong type is an error that names the param;
 * null is "not set" and gives the default.
 *
 * @internal
 */
final readonly class Settings
{
    private const string ROOT = 'rasuvaeff/yii3-ab-testing-db';

    public AbExperimentsTableName $experimentsTable;

    public AbAssignmentsTableName $assignmentsTable;

    public AbExperimentChangesTableName $changesTable;

    /** Seconds; 0 turns the cache off. */
    public int $cacheTtl;

    public ?string $cacheKey;

    public function __construct(mixed $params)
    {
        $keys = ['tablePrefix', 'table', 'assignmentsTable', 'changesTable', 'cacheTtl', 'cacheKey'];

        if (!\is_array($params)) {
            throw new InvalidArgumentException(sprintf('Params "%s" must be an array', self::ROOT));
        }

        foreach (array_diff(array_keys($params), $keys) as $unknown) {
            throw new InvalidArgumentException(
                sprintf('Unknown param "%s.%s", expected one of: %s', self::ROOT, $unknown, implode(', ', $keys)),
            );
        }

        $prefix = self::string('tablePrefix', $params['tablePrefix'] ?? '');
        $this->experimentsTable = new AbExperimentsTableName($prefix . self::string('table', $params['table'] ?? 'ab_experiments'));
        $this->assignmentsTable = new AbAssignmentsTableName(
            $prefix . self::string('assignmentsTable', $params['assignmentsTable'] ?? 'ab_assignments'),
        );
        $this->changesTable = new AbExperimentChangesTableName(
            $prefix . self::string('changesTable', $params['changesTable'] ?? 'ab_experiment_changes'),
        );
        $this->cacheTtl = self::seconds($params['cacheTtl'] ?? 60);
        $this->cacheKey = isset($params['cacheKey']) ? self::cacheKey($params['cacheKey']) : null;
    }

    private static function string(string $param, mixed $value): string
    {
        return \is_string($value) ? $value : throw self::invalid($param, 'a string', $value);
    }

    /**
     * PSR-16 reserves these characters, and a cache refuses an empty key too. A cache that
     * refuses is taken for one that is down: there would be no cache and no error.
     */
    public static function isCacheKey(string $key): bool
    {
        return preg_match('/^[^{}()\/\\\\@:]+\z/', $key) === 1;
    }

    private static function cacheKey(mixed $value): string
    {
        $key = self::string('cacheKey', $value);

        return self::isCacheKey($key) ? $key : throw new InvalidArgumentException(sprintf(
            'Param "%s.cacheKey" must not be empty or hold any of {}()/\@:, got "%s"',
            self::ROOT,
            $key,
        ));
    }

    private static function seconds(mixed $value): int
    {
        return \is_int($value) && $value >= 0 ? $value : throw self::invalid('cacheTtl', 'a number of seconds, 0 or more', $value);
    }

    private static function invalid(string $param, string $expected, mixed $actual): InvalidArgumentException
    {
        return new InvalidArgumentException(sprintf(
            'Param "%s.%s" must be %s, got %s',
            self::ROOT,
            $param,
            $expected,
            \is_int($actual) ? $actual : get_debug_type($actual),
        ));
    }
}
