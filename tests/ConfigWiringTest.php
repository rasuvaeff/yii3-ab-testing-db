<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\AssignmentStore;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\ExperimentProvider;
use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;
use Rasuvaeff\Yii3AbTestingDb\Console\DisableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\TargetExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Testo\Assert;
use Testo\Codecov\CoversNothing;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;
use Yiisoft\Di\StateResetter;
use Yiisoft\Test\Support\Clock\StaticClock;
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
        $switchedOff = $this->container([CacheInterface::class => new MemorySimpleCache()], ['cache_ttl' => 0])->get(ExperimentProvider::class);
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
     */
    public function theStoreIsUsedOnlyWhenTheApplicationBindsIt(): void
    {
        (new DbExperimentRepository($this->db))->create(new Experiment('checkout', ['control' => 1, 'green' => 1], 'control'));
        $now = new StaticClock(new DateTimeImmutable('2026-12-29 12:00:00 UTC'));

        Assert::null($this->container([])->get(AbTesting::class)->store());

        // the recipe of the README
        $container = $this->container([AssignmentStore::class => DbAssignmentStore::class, ClockInterface::class => $now]);
        $variant = $container->get(AbTesting::class)->assign('checkout', 'user-1')->variant;

        Assert::same((new DbAssignmentStore($this->db))->get('checkout', 'user-1')?->variant, $variant);
        Assert::same(
            $this->db->createCommand('SELECT stored_at FROM ab_assignments')->queryScalar(),
            '2026-12-29 12:00:00.000000',
        );
    }

    public function theNamesOfTheTablesComeFromTheParams(): void
    {
        $container = $this->container([], ['table_prefix' => 'shop_', 'table' => 'experiments', 'assignments_table' => 'assignments']);

        Assert::same($container->get(AbExperimentsTableName::class)->value, 'shop_experiments');
        Assert::same($container->get(AbAssignmentsTableName::class)->value, 'shop_assignments');
    }

    public function theCommandsAreBuiltByTheContainer(): void
    {
        $container = $this->container([]);

        Assert::same($container->get(DisableExperimentCommand::class)->getName(), 'ab-testing:disable');
        Assert::same($container->get(TargetExperimentCommand::class)->getName(), 'ab-testing:target');
    }

    /**
     * @param array<class-string, mixed> $bindings of the application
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
