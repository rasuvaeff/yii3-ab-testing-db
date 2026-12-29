<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use Closure;
use DateTimeImmutable;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\Exception\InvalidExperimentException;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\PropertyTesting\ArbitraryInterface;
use Rasuvaeff\PropertyTesting\Gen;
use Rasuvaeff\PropertyTesting\Property;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\Exception\ExperimentAlreadyExistsException;
use Rasuvaeff\Yii3AbTestingDb\Exception\ExperimentNotFoundException;
use Rasuvaeff\Yii3AbTestingDb\Exception\RevisionConflictException;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Rasuvaeff\Yii3AbTestingDb\Internal\ExperimentRow;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\BrokenCache;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\WeekendRule;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

#[Test]
#[Covers(DbExperimentRepository::class)]
#[Covers(ExperimentRow::class)]
#[Covers(ExperimentRecord::class)]
final class DbExperimentRepositoryTest
{
    private ConnectionInterface $db;

    private DbExperimentRepository $repository;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->db = Database::migrated();
        $this->repository = new DbExperimentRepository($this->db);
    }

    public function storesTheWholeDefinition(): void
    {
        $record = $this->at('2026-12-29 12:00:00.123456 +03:00')->create(self::checkout());

        Assert::equals($record->experiment, self::checkout());
        Assert::same($record->state, ExperimentState::Running);
        Assert::same($record->revision, 1);
        Assert::same($record->createdAt->format('Y-m-d\TH:i:s.uP'), '2026-12-29T09:00:00.123456+00:00');
        Assert::equals($record->updatedAt, $record->createdAt);
        Assert::equals($this->repository->list(), [$record]);
        Assert::equals($this->repository->get('checkout'), $record);
        Assert::equals($this->repository->getExperiments(), [self::checkout()]);
    }

    /**
     * The id of an allocation tells the report that nothing has changed: it must survive
     * the trip through every database. 1.0 is not 1 for targeting.
     *
     * @param array<string, int> $weights
     */
    #[Property(runs: 60)]
    public function theAllocationIsTheSameAfterTheTable(array $weights, string $salt, string $attribute, mixed $value): void
    {
        $experiment = new Experiment(
            name: 'exp-' . bin2hex(random_bytes(8)),
            variants: ['control' => 1] + $weights,
            fallbackVariant: 'control',
            salt: $salt,
            targeting: (new RuleParser())->parse([
                'type' => 'or',
                'rules' => [
                    ['type' => 'attribute', 'attribute' => $attribute, 'value' => $value],
                    ['type' => 'not', 'rule' => ['type' => 'in', 'attribute' => 'page', 'values' => [$value, 'home']]],
                ],
            ]),
        );
        $stored = $this->repository->create($experiment)->experiment;

        Assert::same($stored->allocationId, $experiment->allocationId);
        Assert::same($stored->saltFingerprint(), $experiment->saltFingerprint());
        Assert::same($stored->variants, $experiment->variants);
    }

    /**
     * @return array<string, ArbitraryInterface>
     */
    public static function theAllocationIsTheSameAfterTheTableGenerators(): array
    {
        return [
            'weights' => Gen::dictOf(Gen::regex('[a-z][a-z0-9_-]{0,20}'), Gen::intBetween(0, 10_000), 0, 5),
            'salt' => Gen::regex('[A-Za-z0-9._-]{1,128}'),
            'attribute' => Gen::elements(['country', 'device']),
            'value' => Gen::anyOf(Gen::string(), Gen::int(), Gen::floatBetween(-1.0e9, 1.0e9), Gen::bool()),
        ];
    }

    /**
     * @return iterable<string, array{array<string, int>, string, string, mixed}>
     */
    public static function theAllocationIsTheSameAfterTheTableExamples(): iterable
    {
        yield 'whole float' => [['green' => 1], 's', 'version', 1.0];
        yield 'long float' => [['green' => 1], 's', 'version', 0.1 + 0.2];
        yield 'large integer' => [['green' => 1], 's', 'id', PHP_INT_MAX];
        yield 'four-byte text' => [['green' => 1], 's', 'city', '😀 Köln'];
        yield 'backslash and quotes' => [['green' => 1], 's', 'city', '\\"\'/'];
        yield 'empty text' => [['green' => 1], 's', 'city', ''];
    }

    public function targetingStillDecidesAfterTheTable(): void
    {
        $targeting = $this->repository->create(self::checkout())->experiment->targeting;

        Assert::true($targeting?->matches(new AssignmentContext(attributes: ['device' => 'phone'])));
        Assert::false($targeting->matches(new AssignmentContext(attributes: ['device' => 'desktop'])));
    }

    public function aDisabledExperimentIsCreatedAsADraft(): void
    {
        $this->repository->create(self::experiment('checkout', enabled: false));

        Assert::same($this->repository->get('checkout')->state, ExperimentState::Draft);
        Assert::false($this->repository->getExperiments()[0]->enabled);
    }

    public function listsByName(): void
    {
        $this->repository->create(self::experiment('search'));
        $this->repository->create(self::experiment('checkout'));

        Assert::same(
            array_map(static fn(ExperimentRecord $record): string => $record->experiment->name, $this->repository->list()),
            ['checkout', 'search'],
        );
        Assert::same(
            array_map(static fn(Experiment $experiment): string => $experiment->name, $this->repository->getExperiments()),
            ['checkout', 'search'],
        );
    }

    public function anUpdateReplacesTheDefinition(): void
    {
        $this->at('2026-12-29 12:00:00 UTC')->create(self::experiment('checkout'));
        $record = $this->at('2026-12-30 12:00:00 UTC')->update(self::checkout(), expectedRevision: 1);

        Assert::equals($record->experiment, self::checkout());
        Assert::same($record->revision, 2);
        Assert::same($record->createdAt->format('Y-m-d'), '2026-12-29');
        Assert::same($record->updatedAt->format('Y-m-d'), '2026-12-30');
        Assert::equals($this->repository->get('checkout'), $record);
    }

    public function aChangeTouchesOneExperiment(): void
    {
        $this->repository->create(self::experiment('checkout'));
        $this->repository->create(self::experiment('search'));
        $this->repository->reweight('search', ['control' => 1]);

        Assert::same($this->repository->get('search')->experiment->variants, ['control' => 1]);
        Assert::same($this->repository->get('checkout')->experiment->variants, ['control' => 50, 'green' => 50]);
        Assert::same($this->repository->get('checkout')->revision, 1);
    }

    /**
     * An operator reads the table as well as the application.
     */
    public function theColumnsAreReadable(): void
    {
        $this->repository->create(new Experiment(
            name: 'checkout',
            variants: ['green' => 1, 'control' => 1],
            fallbackVariant: 'control',
            targeting: (new RuleParser())->parse(['type' => 'attribute', 'attribute' => 'page', 'value' => '/köln']),
        ));

        Assert::same(
            (new Query($this->db))->select(['state', 'variants', 'salt', 'targeting'])->from('ab_experiments')->one(),
            [
                'state' => 'running',
                'variants' => '{"control":1,"green":1}',
                'salt' => 'checkout',
                'targeting' => '{"type":"attribute","attribute":"page","value":"/köln"}',
            ],
        );
    }

    public function targetingMayUseRulesOfTheApplication(): void
    {
        $repository = new DbExperimentRepository($this->db, rules: new RuleParser(new WeekendRule()));
        $repository->create(new Experiment('checkout', ['control' => 1], 'control', targeting: new WeekendRule()));

        Assert::instanceOf($repository->getExperiments()[0]->targeting, WeekendRule::class);
    }

    /**
     * Two people have the same page open: the second does not overwrite the first.
     */
    public function anOldRevisionIsRefused(): void
    {
        $this->repository->create(self::experiment('checkout'));
        $this->repository->reweight('checkout', ['control' => 10, 'green' => 90], expectedRevision: 1);
        $refused = false;

        try {
            $this->repository->update(self::experiment('checkout'), expectedRevision: 1);
        } catch (RevisionConflictException $conflict) {
            $refused = $conflict->getMessage() === 'Experiment "checkout" is not at revision 1';
        }

        Assert::true($refused);
        Assert::same($this->repository->get('checkout')->experiment->variants, ['control' => 10, 'green' => 90]);
        Assert::same($this->repository->get('checkout')->revision, 2);
    }

    /**
     * @param Closure(DbExperimentRepository): ExperimentRecord $change
     */
    #[DataProvider('changesProvider')]
    public function anOldRevisionIsRefusedByEveryChange(Closure $change): void
    {
        $this->repository->create(self::experiment('checkout'));
        $this->repository->disable('checkout');
        Expect::exception(RevisionConflictException::class);

        $change($this->repository);
    }

    public static function changesProvider(): iterable
    {
        yield 'enable' => [static fn(DbExperimentRepository $experiments): ExperimentRecord => $experiments->enable('checkout', 1)];
        yield 'disable' => [static fn(DbExperimentRepository $experiments): ExperimentRecord => $experiments->disable('checkout', 1)];
        yield 'reweight' => [static fn(DbExperimentRepository $experiments): ExperimentRecord => $experiments->reweight('checkout', ['control' => 1], 1)];
        yield 'target' => [static fn(DbExperimentRepository $experiments): ExperimentRecord => $experiments->target('checkout', null, 1)];
    }

    /**
     * The state tells whether anyone has ever taken part.
     */
    public function theSwitchKeepsTheRest(): void
    {
        $this->repository->create(new Experiment(
            name: 'checkout',
            variants: ['control' => 1, 'green' => 3],
            fallbackVariant: 'green',
            enabled: false,
            salt: 'second-round',
            targeting: self::checkout()->targeting,
        ));
        $allocation = $this->repository->get('checkout')->experiment->allocationId;

        Assert::same($this->repository->disable('checkout')->state, ExperimentState::Draft);
        Assert::same($this->repository->enable('checkout', 2)->state, ExperimentState::Running);
        Assert::true($this->repository->getExperiments()[0]->enabled);
        Assert::same($this->repository->disable('checkout')->state, ExperimentState::Stopped);
        Assert::false($this->repository->getExperiments()[0]->enabled);
        $record = $this->repository->disable('checkout');
        Assert::same($record->state, ExperimentState::Stopped);
        Assert::same($record->revision, 5);
        Assert::same($record->experiment->allocationId, $allocation);
        Assert::same($record->experiment->fallbackVariant, 'green');
    }

    public function weightsAndTargetingChangeAlone(): void
    {
        $this->repository->create(self::checkout());
        $reweighted = $this->repository->reweight('checkout', ['control' => 20, 'blue' => 5, 'green' => 75])->experiment;

        Assert::equals($reweighted, new Experiment(
            name: 'checkout',
            variants: ['control' => 20, 'blue' => 5, 'green' => 75],
            fallbackVariant: 'control',
            salt: 'checkout-2',
            targeting: self::checkout()->targeting,
        ));

        $open = $this->repository->target('checkout', null);
        Assert::equals($open->experiment, new Experiment(
            name: 'checkout',
            variants: ['control' => 20, 'blue' => 5, 'green' => 75],
            fallbackVariant: 'control',
            salt: 'checkout-2',
        ));
        Assert::same($open->state, ExperimentState::Running);
        Assert::equals($this->repository->target('checkout', self::checkout()->targeting)->experiment, $reweighted);
    }

    public function wrongWeightsChangeNothing(): void
    {
        $this->repository->create(self::experiment('checkout'));
        $refused = false;

        try {
            $this->repository->reweight('checkout', ['green' => 100]);
        } catch (InvalidExperimentException) {
            $refused = true;
        }

        Assert::true($refused);
        Assert::same($this->repository->get('checkout')->revision, 1);
    }

    public function aSecondExperimentWithTheNameIsRefused(): void
    {
        $this->repository->create(self::experiment('checkout'));
        Expect::exception(ExperimentAlreadyExistsException::class)->withMessage('Experiment "checkout" already exists');

        $this->repository->create(self::experiment('checkout'));
    }

    /**
     * PostgreSQL refuses everything after a failed statement of a transaction.
     */
    public function aRefusedNameDoesNotBreakTheTransactionOfTheCaller(): void
    {
        $this->repository->create(self::experiment('checkout'));
        $this->db->transaction(function (): void {
            try {
                $this->repository->create(self::experiment('checkout'));
            } catch (ExperimentAlreadyExistsException) {
                $this->repository->create(self::experiment('search'));
            }
        });

        Assert::count($this->repository->list(), 2);
    }

    /**
     * @param Closure(DbExperimentRepository): mixed $use
     */
    #[DataProvider('unknownProvider')]
    public function anUnknownExperimentIsNamed(Closure $use): void
    {
        Expect::exception(ExperimentNotFoundException::class)->withMessage('There is no experiment "search"');

        $use($this->repository);
    }

    public static function unknownProvider(): iterable
    {
        yield 'get' => [static fn(DbExperimentRepository $experiments): mixed => $experiments->get('search')];
        yield 'update' => [static fn(DbExperimentRepository $experiments): mixed => $experiments->update(self::experiment('search'), 1)];
        yield 'enable' => [static fn(DbExperimentRepository $experiments): mixed => $experiments->enable('search')];
    }

    /**
     * @param array<string, int|string|null> $columns
     */
    #[DataProvider('invalidRowsProvider')]
    public function aRowEditedByHandIsNamedWhenItIsWrong(array $columns, string $message): void
    {
        $this->repository->create(self::experiment('checkout'));
        $this->db->createCommand()->update('ab_experiments', $columns, ['name' => 'checkout'])->execute();
        Expect::exception(InvalidExperimentException::class)
            ->withMessageContaining('Invalid row "checkout" in the table of experiments: ' . $message);

        $this->repository->getExperiments();
    }

    public static function invalidRowsProvider(): iterable
    {
        yield 'state' => [['state' => 'on'], 'column "state" cannot be read'];
        yield 'variants are not JSON' => [['variants' => "{'control':1}"], 'column "variants" cannot be read'];
        yield 'variants are a number' => [['variants' => '1'], 'column "variants" cannot be read'];
        yield 'weight as text' => [['variants' => '{"control":"1"}'], 'Weight of variant "control" in experiment "checkout" must be a non-negative integer, got string'];
        yield 'fallback' => [['fallback_variant' => 'blue'], 'Fallback variant "blue" does not exist'];
        yield 'empty salt' => [['salt' => ''], 'Salt "" of experiment "checkout" must be'];
        // must not open the experiment to everyone
        yield 'empty targeting' => [['targeting' => ''], 'column "targeting" cannot be read'];
        yield 'targeting is null as JSON' => [['targeting' => 'null'], 'column "targeting" cannot be read'];
        yield 'unknown rule' => [['targeting' => '{"type":"moon"}'], ''];
        yield 'date' => [['updated_at' => 'yesterday'], 'column "updated_at" cannot be read'];
    }

    public function theRevisionMayComeAsText(): void
    {
        Assert::same((new ExperimentRow(new RuleParser()))->decode(['revision' => '7'] + self::row())->revision, 7);
    }

    /**
     * @param array<string, mixed> $columns
     */
    #[DataProvider('unreadableProvider')]
    public function aColumnOfAnotherTypeIsNamed(array $columns, string $column): void
    {
        Expect::exception(InvalidExperimentException::class)
            ->withMessage(sprintf('Invalid row "checkout" in the table of experiments: column "%s" cannot be read', $column));

        (new ExperimentRow(new RuleParser()))->decode($columns + self::row());
    }

    public static function unreadableProvider(): iterable
    {
        yield 'no revision' => [['revision' => null], 'revision'];
        yield 'revision is a word' => [['revision' => 'first'], 'revision'];
        yield 'salt is a number' => [['salt' => 5], 'salt'];
        yield 'no fallback' => [['fallback_variant' => null], 'fallback_variant'];
    }

    public function aRowWithoutANameIsStillAnError(): void
    {
        Expect::exception(InvalidExperimentException::class)
            ->withMessage('Invalid row "" in the table of experiments: column "name" cannot be read');

        (new ExperimentRow(new RuleParser()))->decode(['name' => 5] + self::row());
    }

    public function theCacheSavesTheQueryUntilSomethingChanges(): void
    {
        $cache = new MemorySimpleCache();
        $repository = new DbExperimentRepository($this->db, cache: $cache);
        $repository->create(self::checkout());
        Assert::equals($repository->getExperiments(), [self::checkout()]);

        $this->db->createCommand()->update('ab_experiments', ['state' => 'stopped'])->execute();
        Assert::equals($repository->getExperiments(), [self::checkout()]);
        Assert::same($repository->list()[0]->state, ExperimentState::Stopped);

        $repository->reweight('checkout', ['control' => 1]);
        Assert::same($repository->getExperiments()[0]->variants, ['control' => 1]);

        $repository->create(self::experiment('search'));
        Assert::count($repository->getExperiments(), 2);
    }

    /**
     * An empty table is an answer too: without it the table would be read on every request.
     */
    public function anEmptyTableIsCachedToo(): void
    {
        $repository = new DbExperimentRepository($this->db, cache: new MemorySimpleCache());
        Assert::same($repository->getExperiments(), []);

        $this->repository->create(self::checkout());

        Assert::same($repository->getExperiments(), []);
    }

    public function theCacheIsKeptForTheGivenTime(): void
    {
        $cache = new class extends \ArrayObject implements \Psr\SimpleCache\CacheInterface {
            public ?int $ttl = null;

            #[\Override]
            public function get(string $key, mixed $default = null): mixed
            {
                return $default;
            }

            #[\Override]
            public function set(string $key, mixed $value, \DateInterval|int|null $ttl = null): bool
            {
                $this->ttl = \is_int($ttl) ? $ttl : null;
                $this[$key] = json_encode($value);

                return true;
            }

            #[\Override]
            public function delete(string $key): bool
            {
                return true;
            }

            #[\Override]
            public function clear(): bool
            {
                return true;
            }

            #[\Override]
            public function getMultiple(iterable $keys, mixed $default = null): iterable
            {
                return [];
            }

            #[\Override]
            public function setMultiple(iterable $values, \DateInterval|int|null $ttl = null): bool
            {
                return true;
            }

            #[\Override]
            public function deleteMultiple(iterable $keys): bool
            {
                return true;
            }

            #[\Override]
            public function has(string $key): bool
            {
                return false;
            }
        };
        (new DbExperimentRepository($this->db, cache: $cache))->getExperiments();
        Assert::same($cache->ttl, 60);

        (new DbExperimentRepository($this->db, cache: $cache, cacheTtl: 5, cacheKey: 'shop'))->getExperiments();
        Assert::same($cache->ttl, 5);
        Assert::same(array_keys($cache->getArrayCopy()), ['ab-testing.experiments.' . substr(hash('sha256', 'ab_experiments'), 0, 16), 'shop']);
    }

    public function aBrokenCacheIsNotAnError(): void
    {
        $repository = new DbExperimentRepository($this->db, cache: new BrokenCache());
        $repository->create(self::checkout());
        $repository->disable('checkout');

        Assert::false($repository->getExperiments()[0]->enabled);
    }

    public function theTableIsTheOneOfItsName(): void
    {
        $this->db->createCommand('CREATE TABLE shop_experiments AS SELECT * FROM ab_experiments')->execute();
        $shop = new DbExperimentRepository($this->db, new AbExperimentsTableName('shop_experiments'));
        $shop->create(self::checkout());

        Assert::count($shop->getExperiments(), 1);
        Assert::same($this->repository->getExperiments(), []);
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(): array
    {
        return [
            'name' => 'checkout',
            'revision' => 1,
            'created_at' => '2026-12-29 12:00:00.000000',
            'updated_at' => '2026-12-29 12:00:00.000000',
            ...(new ExperimentRow(new RuleParser()))->encode(self::experiment('checkout'), ExperimentState::Running),
        ];
    }

    private function at(string $time): DbExperimentRepository
    {
        return new DbExperimentRepository($this->db, clock: new StaticClock(new DateTimeImmutable($time)));
    }

    private static function checkout(): Experiment
    {
        return new Experiment(
            name: 'checkout',
            variants: ['control' => 50, 'green' => 50],
            fallbackVariant: 'control',
            salt: 'checkout-2',
            targeting: (new RuleParser())->parse(['type' => 'attribute', 'attribute' => 'device', 'value' => 'phone']),
        );
    }

    private static function experiment(string $name, bool $enabled = true): Experiment
    {
        return new Experiment(name: $name, variants: ['control' => 50, 'green' => 50], fallbackVariant: 'control', enabled: $enabled);
    }
}
