<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use Closure;
use DateTimeImmutable;
use JsonException;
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
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\BeforeStatement;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\BrokenCache;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\RecordingCache;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\WeekendRule;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception as DbException;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\Log\SimpleLogger;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

#[Test]
#[Covers(DbExperimentRepository::class)]
#[Covers(ExperimentRow::class)]
#[Covers(ExperimentRecord::class)]
#[Covers(InvalidExperimentRecord::class)]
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

        Assert::true($targeting?->matches(new AssignmentContext(attributes: ['device' => 'phone']), 'user-1'));
        Assert::false($targeting->matches(new AssignmentContext(attributes: ['device' => 'desktop']), 'user-1'));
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
     * Written without a decoder that reads it back, the experiment would be gone at once.
     */
    public function targetingThatWouldNotBeReadBackIsNotWritten(): void
    {
        $refused = [];
        $this->repository->create(self::experiment('search'));

        foreach ([
            fn(): ExperimentRecord => $this->repository->create(new Experiment('checkout', ['control' => 1], 'control', targeting: new WeekendRule())),
            fn(): ExperimentRecord => $this->repository->target('search', new WeekendRule()),
        ] as $change) {
            try {
                $change();
            } catch (InvalidExperimentException $failure) {
                $refused[] = strstr($failure->getMessage(), ': ', before_needle: true);
                Assert::instanceOf($failure->getPrevious(), \InvalidArgumentException::class);
                Assert::string($failure->getMessage())->contains($failure->getPrevious()->getMessage());
            }
        }

        Assert::same($refused, ['Targeting of experiment "checkout" cannot be read back', 'Targeting of experiment "search" cannot be read back']);
        Assert::count($this->repository->list(), 1);
        Assert::same($this->repository->get('search')->revision, 1);
    }

    /**
     * An old record of a rule of the application may fail its decoder in any way.
     */
    public function aDecoderThatFailsLeavesTheOthersAlone(): void
    {
        $decoder = new class implements \Rasuvaeff\AbTesting\Targeting\RuleDecoder {
            public bool $broken = false;

            #[\Override]
            public function type(): string
            {
                return 'weekend';
            }

            #[\Override]
            public function decode(array $record, Closure $parse): \Rasuvaeff\AbTesting\Targeting\TargetingRule
            {
                return $this->broken ? throw new \ErrorException('Undefined array key "days"') : new WeekendRule();
            }
        };
        $repository = new DbExperimentRepository($this->db, rules: new RuleParser($decoder));
        $repository->create(new Experiment('checkout', ['control' => 1], 'control', targeting: new WeekendRule()));
        $repository->create(self::experiment('search'));
        $decoder->broken = true;

        Assert::equals($repository->getExperiments(), [self::experiment('search')]);
        Assert::equals($repository->disable('checkout'), new InvalidExperimentRecord('checkout', 'Undefined array key "days"', 'stopped', 2, [
            'variants' => '{"control":1}', 'fallback_variant' => 'control', 'salt' => 'checkout', 'targeting' => '{"type":"weekend"}',
        ]));
    }

    /**
     * MySQL inside a transaction of the caller that has read before: the row is there, but
     * out of sight, and only the server knows it is a duplicate.
     */
    public function aDuplicateOutOfSightIsADuplicate(): void
    {
        foreach ([1062 => ExperimentAlreadyExistsException::class, 1205 => IntegrityException::class] as $code => $exception) {
            BeforeStatement::of($this->db, 'INSERT', static function () use ($code): void {
                throw new IntegrityException('The server says no', ['23000', $code, '']);
            });
            $failure = null;

            try {
                $this->repository->create(self::experiment('checkout'));
            } catch (\Throwable $failure) {
            }

            Assert::instanceOf($failure, $exception);
        }
    }

    #[DataProvider('cacheKeyProvider')]
    public function aKeyTheCacheWouldRefuseIsRefused(string $key): void
    {
        Expect::exception(\InvalidArgumentException::class)
            ->withMessage('Cache key must not be empty or hold any of {}()/\@:, got "' . $key . '"');

        new DbExperimentRepository($this->db, cache: new MemorySimpleCache(), cacheKey: $key);
    }

    public static function cacheKeyProvider(): iterable
    {
        yield 'reserved' => ['tenant:7'];
        yield 'empty' => [''];
    }

    /**
     * The snapshot of an open transaction may be older than the change that has dropped the
     * cached rows.
     */
    public function aReaderInsideATransactionDoesNotFillTheCache(): void
    {
        $cache = new RecordingCache();
        $repository = new DbExperimentRepository($this->db, cache: $cache);
        $this->repository->create(self::experiment('checkout'));
        $this->repository->create(self::experiment('search'));

        $this->db->transaction(static function () use ($repository, $cache): void {
            Assert::count($repository->getExperiments(), 2);
            Assert::same($cache->values, []);
        });

        Assert::count($repository->getExperiments(), 2);
        Assert::count($cache->values, 1);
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
        Expect::exception(RevisionConflictException::class)->withMessage('Experiment "checkout" is not at revision 1');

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
        yield 'enable at a revision' => [static fn(DbExperimentRepository $experiments): mixed => $experiments->enable('search', 1)];
        yield 'disable' => [static fn(DbExperimentRepository $experiments): mixed => $experiments->disable('search')];
        yield 'reweight' => [static fn(DbExperimentRepository $experiments): mixed => $experiments->reweight('search', ['control' => 1])];
        yield 'target' => [static fn(DbExperimentRepository $experiments): mixed => $experiments->target('search', null, 1)];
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

        $this->repository->get('checkout');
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
        yield 'date of creation' => [['created_at' => '2026-12-29'], 'column "created_at" cannot be read'];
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
        yield 'state is a number' => [['state' => 1], 'state'];
        yield 'date is a number' => [['created_at' => 20_261_229], 'created_at'];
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
    /**
     * A page that asks for one experiment does not pay for the others, and does not log them.
     */
    public function onlyTheRowThatIsAskedForIsDecoded(): void
    {
        $log = new SimpleLogger();
        $repository = new DbExperimentRepository($this->db, logger: $log);
        $repository->create(self::experiment('checkout'));
        $repository->create(self::experiment('search'));
        $this->damage('search', ['variants' => 'x']);

        $definitions = $repository->getDefinitions();

        Assert::same(array_keys($definitions), ['checkout', 'search']);
        Assert::equals($definitions['checkout'](), self::experiment('checkout'));
        Assert::same($log->getMessages(), []);
        Assert::null($definitions['search']());
        Assert::count($log->getMessages(), 1);
    }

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

    /**
     * Without the marker the old rows must not stay as well.
     */
    public function theCachedRowsAreDroppedWhenTheMarkerIsNotWritten(): void
    {
        $this->repository->create(new Experiment('checkout', ['control' => 1], 'control'));
        $cache = new RecordingCache();
        $repository = new DbExperimentRepository($this->db, cache: $cache);
        $repository->getExperiments();
        Assert::count($cache->values, 1);
        $cache->writable = false;

        $this->db->transaction(static function () use ($repository): void {
            $repository->disable('checkout');
        });

        Assert::same($cache->values, []);
        $cache->writable = true;
        Assert::false($repository->getExperiments()[0]->enabled);
    }

    /**
     * The change is saved: a client that fails with an error of PHP does not undo it.
     */
    public function aCacheThatFailsWithAnErrorDoesNotFailTheChange(): void
    {
        $this->repository->create(new Experiment('checkout', ['control' => 1], 'control'));
        $cache = new RecordingCache();
        $cache->writable = false;
        $cache->deletable = false;
        $repository = new DbExperimentRepository($this->db, cache: $cache);

        $this->db->transaction(static function () use ($repository): void {
            $repository->disable('checkout');
        });

        Assert::same($this->repository->get('checkout')->revision, 2);
        Assert::count($this->repository->history('checkout'), 2);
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
     * A later version of the library may refuse what an earlier one has stored: that
     * experiment is gone, the others go on, and the operator is told.
     */
    public function aRowThatIsNotValidLeavesTheOthersAlone(): void
    {
        $log = new SimpleLogger();
        $repository = new DbExperimentRepository($this->db, cache: new MemorySimpleCache(), logger: $log);

        foreach (['banner', 'checkout', 'search'] as $name) {
            $repository->create(self::experiment($name));
        }

        $this->damage('checkout', ['variants' => '{"control":"50","green":50}']);
        $reason = 'Weight of variant "control" in experiment "checkout" must be a non-negative integer, got string';
        $names = static fn(DbExperimentRepository $experiments): array => array_map(
            static fn(Experiment $experiment): string => $experiment->name,
            $experiments->getExperiments(),
        );

        Assert::same($names($repository), ['banner', 'search']);
        Assert::same($log->getMessages(), [[
            'level' => 'error',
            'message' => 'Row "checkout" in the table of experiments is not a valid experiment and is left out: ' . $reason,
            'context' => ['name' => 'checkout', 'reason' => $reason],
        ]]);
        // the rows of the cache are read the same way
        Assert::same($names($repository), ['banner', 'search']);
        Assert::count($log->getMessages(), 2);
        // nobody to tell is no error either
        Assert::same($names($this->repository), ['banner', 'search']);

        $records = $repository->list();
        Assert::equals($records[1], new InvalidExperimentRecord('checkout', $reason, 'running', 1, definition: ['variants' => '{"control":"50","green":50}', 'fallback_variant' => 'control', 'salt' => 'checkout', 'targeting' => null]));
        Assert::same(
            array_map(static fn(object $record): string => $record::class, $records),
            [ExperimentRecord::class, InvalidExperimentRecord::class, ExperimentRecord::class],
        );
    }

    /**
     * The kill switch must not depend on what this version can read; and a row that cannot
     * be read cannot be repaired by something that reads it first.
     */
    public function aRowThatIsNotValidIsSwitchedAndReplacedWithoutBeingRead(): void
    {
        $this->repository->create(self::experiment('checkout'));
        $this->repository->create(self::experiment('search'));
        $this->damage('search', ['variants' => 'control']);
        $reason = 'column "variants" cannot be read';
        $definition = ['variants' => 'control', 'fallback_variant' => 'control', 'salt' => 'search', 'targeting' => null];

        Assert::equals($this->repository->disable('search'), new InvalidExperimentRecord('search', $reason, 'stopped', 2, $definition));
        Assert::equals($this->repository->enable('search', 2), new InvalidExperimentRecord('search', $reason, 'running', 3, $definition));

        $refused = [];

        foreach (['reweight', 'target'] as $part) {
            try {
                $part === 'reweight'
                    ? $this->repository->reweight('search', ['control' => 1])
                    : $this->repository->target('search', null);
            } catch (InvalidExperimentException $failure) {
                $refused[] = $failure->getMessage();
            }
        }

        $message = 'Invalid row "search" in the table of experiments: column "variants" cannot be read. '
            . 'A part of it cannot be changed: replace the whole definition with update() or ab-testing:update';
        Assert::same($refused, [$message, $message]);
        Assert::same($this->repository->list()[1]->revision, 3);

        $repaired = new Experiment('search', ['control' => 1, 'green' => 3], 'green', enabled: false);
        $record = $this->repository->update($repaired, expectedRevision: 3);

        Assert::equals($record->experiment, $repaired);
        Assert::same($record->state, ExperimentState::Stopped);
        Assert::same($record->revision, 4);
        Assert::equals($this->repository->getExperiments(), [self::experiment('checkout'), $repaired]);
        Assert::same($this->repository->reweight('search', ['green' => 1])->revision, 5);
    }

    /**
     * A draft stays a draft, anything else that is switched off is stopped: also a state
     * nobody can read.
     */
    #[DataProvider('statesProvider')]
    public function theStateFollowsTheSwitchWhateverTheRowHolds(string $stored, bool $enabled, ExperimentState $expected): void
    {
        foreach (['updated', 'switched'] as $name) {
            $this->repository->create(self::experiment($name));
            $this->damage($name, ['state' => $stored]);
        }

        $updated = $this->repository->update(self::experiment('updated', $enabled), expectedRevision: 1);
        $switched = $enabled ? $this->repository->enable('switched') : $this->repository->disable('switched');

        Assert::same($updated->state, $expected);
        Assert::same($updated->experiment->enabled, $enabled);
        Assert::instanceOf($switched, ExperimentRecord::class);
        Assert::same($switched->state, $expected);
        Assert::same($switched->revision, 2);
    }

    public static function statesProvider(): iterable
    {
        yield 'a draft is switched off' => ['draft', false, ExperimentState::Draft];
        yield 'a running one is switched off' => ['running', false, ExperimentState::Stopped];
        yield 'a stopped one is switched off' => ['stopped', false, ExperimentState::Stopped];
        yield 'an unknown state is switched off' => ['on', false, ExperimentState::Stopped];
        yield 'a draft is switched on' => ['draft', true, ExperimentState::Running];
        yield 'a stopped one is switched on' => ['stopped', true, ExperimentState::Running];
        yield 'an unknown state is switched on' => ['on', true, ExperimentState::Running];
    }

    public function aSwitchTouchesNothingButTheState(): void
    {
        $this->at('2026-12-29 12:00:00 UTC')->create(self::checkout());
        $this->repository->create(self::experiment('search'));
        $stored = (new Query($this->db))->select(['variants', 'fallback_variant', 'salt', 'targeting', 'created_at'])->from('ab_experiments')->orderBy('name');
        $before = $stored->all();

        $record = $this->at('2026-12-30 12:00:00 UTC')->disable('checkout');

        Assert::instanceOf($record, ExperimentRecord::class);
        Assert::same($record->updatedAt->format('Y-m-d H:i'), '2026-12-30 12:00');
        Assert::same($record->createdAt->format('Y-m-d H:i'), '2026-12-29 12:00');
        Assert::same($stored->all(), $before);
        Assert::same($this->repository->get('search')->state, ExperimentState::Running);
        Assert::same($this->repository->get('search')->revision, 1);
    }

    public function anUpdateRepairsADateOfCreationThatCannotBeRead(): void
    {
        $this->at('2026-12-29 12:00:00 UTC')->create(self::experiment('checkout'));
        $this->damage('checkout', ['created_at' => 'yesterday']);

        $record = $this->at('2026-12-30 12:00:00 UTC')->update(self::experiment('checkout'), expectedRevision: 1);

        Assert::same($record->createdAt->format('Y-m-d H:i'), '2026-12-30 12:00');
        Assert::equals($record->updatedAt, $record->createdAt);
    }

    /**
     * Somebody changes the experiment between the read and the write of a change that
     * names no revision: nothing of theirs is overwritten.
     */
    public function aChangeWithoutARevisionIsRefusedWhenSomebodyGetsInBetween(): void
    {
        $this->repository->create(self::experiment('checkout'));
        BeforeStatement::of($this->db, 'UPDATE', function (): void {
            (new DbExperimentRepository($this->db))->target('checkout', self::checkout()->targeting, 1);
        });
        $refused = false;

        try {
            $this->repository->reweight('checkout', ['control' => 1]);
        } catch (RevisionConflictException $conflict) {
            $refused = $conflict->getMessage() === 'Experiment "checkout" is not at revision 1';
        }

        Assert::true($refused);
        Assert::same($this->repository->get('checkout')->experiment->variants, ['control' => 50, 'green' => 50]);
        Assert::equals($this->repository->get('checkout')->experiment->targeting, self::checkout()->targeting);
    }

    /**
     * The switch reads nothing, so there is nothing to get in between: it is never refused
     * without a revision.
     */
    public function aSwitchWithoutARevisionIsAppliedWhenSomebodyGetsInBetween(): void
    {
        $this->repository->create(self::experiment('checkout'));
        BeforeStatement::of($this->db, 'UPDATE', function (): void {
            (new DbExperimentRepository($this->db))->reweight('checkout', ['control' => 1], 1);
        });

        $record = $this->repository->disable('checkout');

        Assert::instanceOf($record, ExperimentRecord::class);
        Assert::same($record->state, ExperimentState::Stopped);
        Assert::same($record->revision, 3);
        Assert::same($record->experiment->variants, ['control' => 1]);
    }

    /**
     * Every failure of a statement may come as the exception of a broken constraint: a lock
     * wait timeout, a text the table cannot hold. "Already exists" would send the operator
     * to look for a row that is not there.
     *
     * @param Closure(ConnectionInterface): void $prepare
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('failuresProvider')]
    public function aFailureThatIsNotADuplicateIsReportedAsItIs(Closure $prepare, string $exception, string $message): void
    {
        $prepare($this->db);
        $repository = new DbExperimentRepository($this->db, new AbExperimentsTableName('shop_experiments'));
        $failure = null;

        try {
            $repository->create(self::experiment('checkout'));
        } catch (\Throwable $failure) {
        }

        Assert::instanceOf($failure, $exception);
        Assert::string($failure->getMessage())->contains('INSERT INTO');
        Assert::string($failure->getMessage())->contains($message);
    }

    public static function failuresProvider(): iterable
    {
        // the table of the migration and a column that the insert does not fill
        $table = static function (ConnectionInterface $db): void {
            $db->createCommand(<<<'SQL'
                CREATE TABLE shop_experiments (
                    name varchar(64) NOT NULL PRIMARY KEY, state varchar(16) NOT NULL, variants text NOT NULL,
                    fallback_variant varchar(64) NOT NULL, salt varchar(128) NOT NULL, targeting text NULL,
                    revision integer NOT NULL, created_at varchar(26) NOT NULL, updated_at varchar(26) NOT NULL,
                    extra varchar(8) NOT NULL
                )
                SQL)->execute();
        };

        yield 'the table is not there' => [static function (): void {}, DbException::class, 'shop_experiments'];
        yield 'a constraint that is not the name' => [$table, IntegrityException::class, 'extra'];
        yield 'and nobody can tell whether the row is there' => [
            static function (ConnectionInterface $db) use ($table): void {
                $table($db);
                BeforeStatement::of($db, 'SELECT * FROM', static function () use ($db): void {
                    $db->createCommand('DROP TABLE shop_experiments')->execute();
                });
            },
            IntegrityException::class,
            'extra',
        ];
    }

    /**
     * Nobody here knows when the transaction of the caller is committed. A page view in
     * between would cache what was true before the change, and the kill switch would not
     * act for as long as the cache lives.
     */
    public function aChangeInsideATransactionOfTheCallerTurnsTheCacheOff(): void
    {
        $cache = new RecordingCache();
        $repository = new DbExperimentRepository($this->db, cache: $cache, cacheTtl: 30);
        $rows = 'ab-testing.experiments.' . substr(hash('sha256', 'ab_experiments'), 0, 16);
        $changing = 'ab-testing.changing.' . substr(hash('sha256', $rows), 0, 16);
        $repository->create(self::experiment('checkout'));
        $repository->create(self::experiment('search'));
        // the statement is committed: dropping the rows is enough
        Assert::same($cache->values, []);
        Assert::true($repository->getExperiments()[0]->enabled);
        Assert::same(array_keys($cache->values), [$rows]);
        $before = $cache->values[$rows];
        $cache->written = [];

        $this->db->transaction(function () use ($repository, $cache, $rows, $changing, $before): void {
            $repository->disable('checkout');
            Assert::same($cache->values, [$changing => true]);
            Assert::same($cache->written, [[$changing, true, 30]]);

            // a page view before the commit
            Assert::false($repository->getExperiments()[0]->enabled);
            Assert::count($repository->getExperiments(), 2);
            Assert::same($cache->values, [$changing => true]);

            // another server was reading the table when the marker appeared, and has cached what it read
            $cache->values[$rows] = $before;
        });

        Assert::false($repository->getExperiments()[0]->enabled);
        Assert::same($cache->values, [$changing => true, $rows => $before]);

        // both have expired
        $cache->values = [];
        Assert::false($repository->getExperiments()[0]->enabled);
        Assert::same(array_keys($cache->values), [$rows]);
        Assert::false($repository->getExperiments()[0]->enabled);
    }

    public function everyKindOfChangeInsideATransactionTurnsTheCacheOff(): void
    {
        $cache = new RecordingCache();
        $repository = new DbExperimentRepository($this->db, cache: $cache, cacheKey: 'shop');
        $changing = 'ab-testing.changing.' . substr(hash('sha256', 'shop'), 0, 16);
        $changes = [
            static fn(): mixed => $repository->create(self::experiment('checkout')),
            static fn(): mixed => $repository->update(self::checkout(), 1),
            static fn(): mixed => $repository->enable('checkout'),
        ];

        foreach ($changes as $change) {
            $cache->values = ['shop' => []];
            $this->db->transaction($change);

            Assert::same($cache->values, [$changing => true]);
        }

        Assert::same(array_column($cache->written, 2), [60, 60, 60]);
    }

    /**
     * It could not say whether a change waits for its commit.
     */
    public function aCacheThatDoesNotAnswerIsNotWrittenTo(): void
    {
        $cache = new RecordingCache();
        $repository = new DbExperimentRepository($this->db, cache: $cache);
        $repository->create(self::checkout());
        $repository->create(self::experiment('search'));
        $cache->readable = false;

        Assert::equals($repository->getExperiments(), [self::checkout(), self::experiment('search')]);
        Assert::same($cache->written, []);
    }

    /**
     * The cache is shared with whatever else the application runs: what is found there is
     * taken for rows only as far as it looks like rows.
     */
    public function whatIsInTheCacheIsNotTrustedBlindly(): void
    {
        $cache = new RecordingCache();
        $log = new SimpleLogger();
        $repository = new DbExperimentRepository($this->db, cache: $cache, cacheKey: 'shop', logger: $log);
        $repository->create(self::checkout());
        $repository->create(self::experiment('search'));
        $repository->getExperiments();
        $rows = $cache->values['shop'];

        foreach (['rows', false, 5] as $value) {
            $cache->values['shop'] = $value;

            Assert::count($repository->getExperiments(), 2);
            Assert::same($cache->values['shop'], $rows);
        }

        $cache->values['shop'] = ['row', $rows[1]];

        Assert::equals($repository->getExperiments(), [self::experiment('search')]);
        Assert::same($log->getMessages()[0]['message'], 'Row "" in the table of experiments is not a valid experiment and is left out: column "state" cannot be read');
        Assert::count($log->getMessages(), 1);

        $cache->values['shop'] = [['name' => 5]];

        Assert::same(array_keys($repository->getDefinitions()), ['']);
    }

    /**
     * `json_encode()` prints a float by `serialize_precision` of the process: the rule that
     * came back would be another rule, and the allocation another allocation.
     */
    public function theStoredRuleDoesNotDependOnTheSettingsOfTheProcess(): void
    {
        $precision = ini_set('serialize_precision', '14');

        try {
            $experiment = new Experiment('checkout', ['control' => 1], 'control', targeting: (new RuleParser())->parse(
                ['type' => 'attribute', 'attribute' => 'score', 'value' => 0.1 + 0.2],
            ));
            $stored = $this->repository->create($experiment)->experiment;

            Assert::same($stored->allocationId, $experiment->allocationId);
            Assert::same(
                (new Query($this->db))->select('targeting')->from('ab_experiments')->scalar(),
                '{"type":"attribute","attribute":"score","value":0.30000000000000004}',
            );
            Assert::same(ini_get('serialize_precision'), '14');
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }
    }

    #[DataProvider('jsonProvider')]
    public function writesJsonThatReadsBackAsTheSameValue(mixed $value, string $json): void
    {
        Assert::same(ExperimentRow::json($value), $json);
        Assert::same(json_decode($json, associative: true), $value);
    }

    public static function jsonProvider(): iterable
    {
        yield 'short float' => [0.1, '0.1'];
        yield 'float of 15 digits' => [5.0e-324, '4.94065645841247E-324'];
        yield 'float of 16 digits' => [0.1234567890123456, '0.1234567890123456'];
        yield 'float of 17 digits' => [0.1 + 0.2, '0.30000000000000004'];
        yield 'whole float' => [1.0, '1.0'];
        yield 'negative whole float' => [-2.0, '-2.0'];
        yield 'large float' => [1.0e25, '1.0E+25'];
        yield 'integer' => [PHP_INT_MAX, '9223372036854775807'];
        yield 'text' => ['/köln "a"', '"/köln \"a\""'];
        yield 'null' => [null, 'null'];
        yield 'true' => [true, 'true'];
        yield 'empty list' => [[], '[]'];
        yield 'list' => [[1, 1.0, 'a', [], ['b' => 0.5]], '[1,1.0,"a",[],{"b":0.5}]'];
        yield 'map' => [['k/ö' => [true, null], 5 => 'five', 'x' => ['y' => 2.5]], '{"k/ö":[true,null],"5":"five","x":{"y":2.5}}'];
    }

    public function aNumberThatIsNoNumberIsNotWritten(): void
    {
        Expect::exception(JsonException::class);

        ExperimentRow::json(['value' => INF]);
    }

    public function tellsWhatItCanOfARowThatCannotBeRead(): void
    {
        $row = new ExperimentRow(new RuleParser());

        Assert::equals(
            $row->read(['name' => 5, 'state' => 7, 'revision' => 'first', 'salt' => 5, 'targeting' => '{"type"'] + self::row()),
            new InvalidExperimentRecord('', 'column "state" cannot be read', '', 0, ['variants' => '{"control":50,"green":50}', 'fallback_variant' => 'control', 'salt' => null, 'targeting' => '{"type"']),
        );
        Assert::equals(
            $row->read(['fallback_variant' => 'blue', 'state' => 'draft', 'revision' => '7'] + self::row()),
            new InvalidExperimentRecord('checkout', 'Fallback variant "blue" does not exist in experiment "checkout"', 'draft', 7, ['variants' => '{"control":50,"green":50}', 'fallback_variant' => 'blue', 'salt' => 'checkout', 'targeting' => null]),
        );
    }

    /**
     * @param array<string, string> $columns
     */
    private function damage(string $name, array $columns): void
    {
        $this->db->createCommand()->update('ab_experiments', $columns, ['name' => $name])->execute();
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
            'state' => 'running',
            ...(new ExperimentRow(new RuleParser()))->encode(self::experiment('checkout')),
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
