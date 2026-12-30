<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Internal;

use InvalidArgumentException;
use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;

/**
 * The params of this package. A misspelt key or a wrong type is an error that names the param.
 *
 * @internal
 */
final readonly class Settings
{
    private const string ROOT = 'rasuvaeff/yii3-ab-testing-db';

    public AbExperimentsTableName $experimentsTable;

    public AbAssignmentsTableName $assignmentsTable;

    /** Seconds; 0 turns the cache off. */
    public int $cacheTtl;

    public ?string $cacheKey;

    public function __construct(mixed $params)
    {
        $keys = ['table_prefix', 'table', 'assignments_table', 'cache_ttl', 'cache_key'];

        if (!\is_array($params) || array_diff(array_keys($params), $keys) !== []) {
            throw new InvalidArgumentException(
                sprintf('Params "%s" must be an array with the keys %s only', self::ROOT, implode(', ', $keys)),
            );
        }

        $prefix = self::string('table_prefix', $params['table_prefix'] ?? '');
        $this->experimentsTable = new AbExperimentsTableName($prefix . self::string('table', $params['table'] ?? 'ab_experiments'));
        $this->assignmentsTable = new AbAssignmentsTableName(
            $prefix . self::string('assignments_table', $params['assignments_table'] ?? 'ab_assignments'),
        );
        $this->cacheTtl = self::seconds($params['cache_ttl'] ?? 60);
        $this->cacheKey = isset($params['cache_key']) ? self::cacheKey($params['cache_key']) : null;
    }

    private static function string(string $param, mixed $value): string
    {
        return \is_string($value) ? $value : throw self::invalid($param, 'a string', $value);
    }

    /**
     * PSR-16 reserves these characters, and a cache refuses an empty key too. A cache that
     * refuses is taken for one that is down: there would be no cache and no error.
     */
    private static function cacheKey(mixed $value): string
    {
        $key = self::string('cache_key', $value);

        return preg_match('/^[^{}()\/\\\\@:]+\z/', $key) === 1 ? $key : throw new InvalidArgumentException(sprintf(
            'Param "%s.cache_key" must not be empty or hold any of {}()/\@:, got "%s"',
            self::ROOT,
            $key,
        ));
    }

    private static function seconds(mixed $value): int
    {
        return \is_int($value) && $value >= 0 ? $value : throw self::invalid('cache_ttl', 'a number of seconds, 0 or more', $value);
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
