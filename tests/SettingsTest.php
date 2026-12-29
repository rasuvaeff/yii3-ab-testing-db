<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use InvalidArgumentException;
use Rasuvaeff\Yii3AbTestingDb\Internal\Settings;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(Settings::class)]
final class SettingsTest
{
    #[DataProvider('defaultsProvider')]
    public function hasDefaults(array $params): void
    {
        $settings = new Settings($params);

        Assert::same($settings->experimentsTable->value, 'ab_experiments');
        Assert::same($settings->assignmentsTable->value, 'ab_assignments');
        Assert::same($settings->cacheTtl, 60);
        Assert::null($settings->cacheKey);
    }

    public static function defaultsProvider(): iterable
    {
        yield 'no params' => [[]];
        yield 'params of the package' => [(require __DIR__ . '/../config/params.php')['rasuvaeff/yii3-ab-testing-db']];
    }

    public function takesTheParams(): void
    {
        $settings = new Settings([
            'table_prefix' => 'shop_',
            'table' => 'experiments',
            'assignments_table' => 'assignments',
            'cache_ttl' => 0,
            'cache_key' => 'shop',
        ]);

        Assert::same($settings->experimentsTable->value, 'shop_experiments');
        Assert::same($settings->assignmentsTable->value, 'shop_assignments');
        Assert::same($settings->cacheTtl, 0);
        Assert::same($settings->cacheKey, 'shop');
    }

    #[DataProvider('invalidProvider')]
    public function namesTheParamThatIsWrong(mixed $params, string $message): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage($message);

        new Settings($params);
    }

    public static function invalidProvider(): iterable
    {
        $root = 'rasuvaeff/yii3-ab-testing-db';
        $keys = "Params \"{$root}\" must be an array with the keys table_prefix, table, assignments_table, cache_ttl, cache_key only";

        yield 'not an array' => ['on', $keys];
        yield 'misspelt key' => [['cache' => ['ttl' => 5]], $keys];
        yield 'table_prefix' => [['table_prefix' => null, 'table' => false], "Param \"{$root}.table\" must be a string, got bool"];
        yield 'assignments_table' => [['assignments_table' => 5], "Param \"{$root}.assignments_table\" must be a string, got 5"];
        yield 'cache_ttl' => [['cache_ttl' => '60'], "Param \"{$root}.cache_ttl\" must be a number of seconds, 0 or more, got string"];
        yield 'negative cache_ttl' => [['cache_ttl' => -1], "Param \"{$root}.cache_ttl\" must be a number of seconds, 0 or more, got -1"];
        yield 'cache_key' => [['cache_key' => ['shop']], "Param \"{$root}.cache_key\" must be a string, got array"];
        yield 'table name' => [['table' => 'a b'], 'Invalid table name "a b"'];
    }
}
