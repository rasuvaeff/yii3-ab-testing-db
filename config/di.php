<?php

declare(strict_types=1);

use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\AbTesting\ExperimentProvider;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentChangesTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\Internal\Settings;
use Yiisoft\Db\Connection\ConnectionInterface;

/** @var array $params */

$settings = static fn (): Settings => new Settings($params['rasuvaeff/yii3-ab-testing-db'] ?? []);
$optional = static fn (ContainerInterface $container, string $id): ?object => $container->has($id) ? $container->get($id) : null;

// AssignmentStore is not bound: a row per visitor is a decision of the application
return [
    AbExperimentsTableName::class => static fn (): AbExperimentsTableName => $settings()->experimentsTable,
    AbAssignmentsTableName::class => static fn (): AbAssignmentsTableName => $settings()->assignmentsTable,
    AbExperimentChangesTableName::class => static fn (): AbExperimentChangesTableName => $settings()->changesTable,
    ExperimentProvider::class => DbExperimentRepository::class,
    DbExperimentRepository::class => static fn (
        ConnectionInterface $db,
        ContainerInterface $container,
    ): DbExperimentRepository => new DbExperimentRepository(
        db: $db,
        table: $settings()->experimentsTable,
        rules: $optional($container, RuleParser::class),
        cache: $settings()->cacheTtl > 0 ? $optional($container, CacheInterface::class) : null,
        cacheTtl: $settings()->cacheTtl,
        cacheKey: $settings()->cacheKey,
        clock: $optional($container, ClockInterface::class),
        logger: $optional($container, LoggerInterface::class),
        changesTable: $settings()->changesTable,
    ),
    DbAssignmentStore::class => static fn (
        ConnectionInterface $db,
        ContainerInterface $container,
    ): DbAssignmentStore => new DbAssignmentStore(
        db: $db,
        table: $settings()->assignmentsTable,
        clock: $optional($container, ClockInterface::class),
    ),
];
