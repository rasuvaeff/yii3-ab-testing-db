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
        Assert::same($settings->changesTable->value, 'ab_experiment_changes');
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
            'tablePrefix' => 'shop_',
            'table' => 'experiments',
            'assignmentsTable' => 'assignments',
            'changesTable' => 'changes',
            'cacheTtl' => 0,
            'cacheKey' => 'shop',
        ]);

        Assert::same($settings->experimentsTable->value, 'shop_experiments');
        Assert::same($settings->assignmentsTable->value, 'shop_assignments');
        Assert::same($settings->changesTable->value, 'shop_changes');
        Assert::same($settings->cacheTtl, 0);
        Assert::same($settings->cacheKey, 'shop');
    }

    /**
     * Whatever else a cache takes for a key: PSR-16 leaves it to the cache.
     */
    #[DataProvider('cacheKeysProvider')]
    public function takesACacheKeyWithoutReservedCharacters(string $key): void
    {
        Assert::same((new Settings(['cacheKey' => $key]))->cacheKey, $key);
    }

    public static function cacheKeysProvider(): iterable
    {
        yield 'letters, digits, dot and underscore' => ['Shop_1.ab'];
        yield 'one character' => ['s'];
        yield 'more than PSR-16 asks a cache to take' => ['shop-ab testing|магазин'];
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
        yield 'not an array' => ['on', "Params \"{$root}\" must be an array"];
        yield 'misspelt key' => [['cacheTtl' => 5, 'cache_ttl' => 5], "Unknown param \"{$root}.cache_ttl\", expected one of: tablePrefix, table, assignmentsTable, changesTable, cacheTtl, cacheKey"];
        yield 'tablePrefix' => [['tablePrefix' => null, 'table' => false], "Param \"{$root}.table\" must be a string, got bool"];
        yield 'assignmentsTable' => [['assignmentsTable' => 5], "Param \"{$root}.assignmentsTable\" must be a string, got 5"];
        yield 'changesTable' => [['changesTable' => 5], "Param \"{$root}.changesTable\" must be a string, got 5"];
        yield 'cacheTtl' => [['cacheTtl' => '60'], "Param \"{$root}.cacheTtl\" must be a number of seconds, 0 or more, got string"];
        yield 'negative cacheTtl' => [['cacheTtl' => -1], "Param \"{$root}.cacheTtl\" must be a number of seconds, 0 or more, got -1"];
        yield 'cacheKey' => [['cacheKey' => ['shop']], "Param \"{$root}.cacheKey\" must be a string, got array"];
        yield 'empty cacheKey' => [['cacheKey' => ''], "Param \"{$root}.cacheKey\" must not be empty or hold any of {}()/\\@:, got \"\""];

        foreach (['{', '}', '(', ')', '/', '\\', '@', ':'] as $reserved) {
            foreach (["shop{$reserved}ab", "shop{$reserved}", "{$reserved}shop"] as $key) {
                yield "cacheKey {$key}" => [
                    ['cacheKey' => $key],
                    "Param \"{$root}.cacheKey\" must not be empty or hold any of {}()/\\@:, got \"{$key}\"",
                ];
            }
        }
        yield 'table name' => [['table' => 'a b'], 'Invalid table name "a b"'];
    }
}
