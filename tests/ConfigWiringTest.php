<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\Exception\UnknownExperimentException;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\ExperimentProvider;
use Rasuvaeff\AbTesting\Web\UserIdProvider;
use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentChangesTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;
use Rasuvaeff\Yii3AbTestingDb\Console\DisableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\TargetExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\UpdateExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261231000000CreateAbExperimentChanges;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Di\StateResetter;
use Yiisoft\Injector\Injector;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\Log\SimpleLogger;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

/**
 * `config/` of this package together with that of `yii3-ab-testing`, in a real container.
 */
#[Test]
#[CoversNothing]
final class ConfigWiringTest
{
    private ConnectionInterface $db;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->db = Database::migrated();
    }

    /**
     * The kill switch in a worker: the operator stops the experiment, the next request
     * sees it.
     */
    public function anOperatorStopsAnExperimentWhileTheApplicationRuns(): void
    {
        $container = $this->container([CacheInterface::class => new MemorySimpleCache()]);
        $repository = $container->get(DbExperimentRepository::class);
        $repository->create(new Experiment('checkout', ['control' => 0, 'green' => 1], 'control'));
        $abTesting = $container->get(AbTesting::class);
        Assert::same($container->get(ExperimentProvider::class), $repository);
        Assert::same($abTesting->assign('checkout', 'user-1')->variant, 'green');

        $repository->disable('checkout');
        $container->get(StateResetter::class)->reset();

        Assert::same($abTesting->assign('checkout', 'user-1')->variant, 'control');
    }

    public function definitionsComeFromTheCacheWhenThereIsOne(): void
    {
        $cached = $this->container([CacheInterface::class => new MemorySimpleCache()])->get(ExperimentProvider::class);
        $notCached = $this->container([])->get(ExperimentProvider::class);
        $switchedOff = $this->container([CacheInterface::class => new MemorySimpleCache()], ['cacheTtl' => 0])->get(ExperimentProvider::class);
        $readings = static fn(): array => array_map(
            static fn(ExperimentProvider $provider): int => \count($provider->getExperiments()),
            [$cached, $notCached, $switchedOff],
        );
        Assert::same($readings(), [0, 0, 0]);

        (new DbExperimentRepository($this->db))->create(new Experiment('checkout', ['control' => 1], 'control'));

        Assert::same($readings(), [0, 1, 1]);
    }

    /**
     * Installing the package for its definitions must not start writing a row per visitor.
     * The recipe is run as the README has it: a name that does not exist would bind nothing
     * and fail nowhere.
     */
    #[DataProvider('readmesProvider')]
    public function theStoreIsUsedOnlyWhenTheApplicationBindsIt(string $readme): void
    {
        (new DbExperimentRepository($this->db))->create(new Experiment('checkout', ['control' => 1, 'green' => 1], 'control'));
        $now = new StaticClock(new DateTimeImmutable('2026-12-29 12:00:00 UTC'));
        $currentUserId = new class implements UserIdProvider {
            #[\Override]
            public function getUserId(ServerRequestInterface $request): string
            {
                return 'user-1';
            }
        };

        Assert::null($this->container([])->get(AbTesting::class)->store());

        $container = $this->container([...self::recipe($readme), 'CurrentUserId' => $currentUserId, ClockInterface::class => $now]);
        $variant = $container->get(AbTesting::class)->assign('checkout', 'user-1')->variant;

        Assert::same((new DbAssignmentStore($this->db))->get('checkout', 'user-1')?->variant, $variant);
        Assert::same(
            $this->db->createCommand('SELECT stored_at FROM ab_assignments')->queryScalar(),
            '2026-12-29 12:00:00.000000',
        );
        Assert::same($container->get(UserIdProvider::class), $currentUserId);
    }

    public static function readmesProvider(): iterable
    {
        yield 'README.md' => ['README.md'];
        yield 'README.ru.md' => ['README.ru.md'];
    }

    /**
     * The other experiments go on, and the log of the application tells about the row.
     */
    public function aRowThatIsNotValidIsReportedToTheLoggerOfTheApplication(): void
    {
        $log = new SimpleLogger();
        $container = $this->container([LoggerInterface::class => $log]);
        $repository = $container->get(DbExperimentRepository::class);
        $repository->create(new Experiment('checkout', ['control' => 0, 'green' => 1], 'control'));
        $repository->create(new Experiment('search', ['control' => 0, 'new' => 1], 'control'));
        $this->db->createCommand()->update('ab_experiments', ['fallback_variant' => 'blue'], ['name' => 'checkout'])->execute();
        $abTesting = $container->get(AbTesting::class);
        $unknown = false;

        try {
            $abTesting->assign('checkout', 'user-1');
        } catch (UnknownExperimentException) {
            $unknown = true;
        }

        Assert::true($unknown);
        Assert::null($abTesting->tryAssign('checkout', 'user-1'));
        Assert::same($abTesting->assign('search', 'user-1')->variant, 'new');
        Assert::same($log->getMessages(), [[
            'level' => 'error',
            'message' => 'Row "checkout" in the table of experiments is not a valid experiment and is left out: '
                . 'Fallback variant "blue" does not exist in experiment "checkout"',
            'context' => ['name' => 'checkout', 'reason' => 'Fallback variant "blue" does not exist in experiment "checkout"'],
        ]]);
    }

    public function theNamesOfTheTablesComeFromTheParams(): void
    {
        $container = $this->container([], ['tablePrefix' => 'shop_', 'table' => 'experiments', 'assignmentsTable' => 'assignments', 'changesTable' => 'changes']);

        Assert::same($container->get(AbExperimentsTableName::class)->value, 'shop_experiments');
        Assert::same($container->get(AbAssignmentsTableName::class)->value, 'shop_assignments');
        Assert::same($container->get(AbExperimentChangesTableName::class)->value, 'shop_changes');
    }

    public function theHistoryIsInTheTableOfTheParams(): void
    {
        $container = $this->container([], ['changesTable' => 'shop_changes']);
        $container->get(Injector::class)->make(M261231000000CreateAbExperimentChanges::class)
            ->up(new MigrationBuilder($this->db, new NullMigrationInformer()));
        $repository = $container->get(DbExperimentRepository::class);
        $repository->create(new Experiment('checkout', ['control' => 1], 'control'));

        Assert::count($repository->history('checkout'), 1);
        Assert::same((new DbExperimentRepository($this->db))->history('checkout'), []);
    }

    public function theCommandsAreBuiltByTheContainer(): void
    {
        $container = $this->container([]);

        foreach ((require __DIR__ . '/../config/params.php')['yiisoft/yii-console']['commands'] as $name => $class) {
            Assert::same($container->get($class)->getName(), $name);
        }

        Assert::same($container->get(DisableExperimentCommand::class)->getName(), 'ab-testing:disable');
        Assert::same($container->get(TargetExperimentCommand::class)->getName(), 'ab-testing:target');
        Assert::same($container->get(UpdateExperimentCommand::class)->getName(), 'ab-testing:update');
    }

    /**
     * The bindings of "The same variant on every device", in the words of the document.
     *
     * @return array<string, mixed>
     */
    private static function recipe(string $readme): array
    {
        preg_match_all('/^```php\n(.*?)^```/ms', (string) file_get_contents(__DIR__ . '/../' . $readme), $examples);
        $recipes = array_values(array_filter(
            $examples[1],
            static fn(string $example): bool => str_contains($example, 'DbAssignmentStore::class'),
        ));
        Assert::count($recipes, 1);

        return eval($recipes[0]);
    }

    /**
     * @param array<string, mixed> $bindings of the application
     * @param array<string, mixed> $own
     */
    private function container(array $bindings, array $own = []): Container
    {
        $params = require __DIR__ . '/../config/params.php';
        $params['rasuvaeff/yii3-ab-testing-db'] = [...$params['rasuvaeff/yii3-ab-testing-db'], ...$own];
        $definitions = static fn(string $package, array $params): array => require $package . '/config/di.php';

        return new Container(ContainerConfig::create()->withDefinitions([
            ...$definitions(__DIR__ . '/../vendor/rasuvaeff/yii3-ab-testing', $params),
            ...$definitions(__DIR__ . '/..', $params),
            ConnectionInterface::class => $this->db,
            ...$bindings,
        ]));
    }
}
