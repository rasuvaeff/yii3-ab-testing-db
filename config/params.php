<?php

declare(strict_types=1);

use Rasuvaeff\Yii3AbTestingDb\Console\CleanupAssignmentsCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\CreateExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\DeleteExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\DisableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\EnableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ExperimentHistoryCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ListExperimentsCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ReweightExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\TargetExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\UpdateExperimentCommand;

return [
    'yiisoft/yii-console' => [
        'commands' => [
            'ab-testing:cleanup' => CleanupAssignmentsCommand::class,
            'ab-testing:create' => CreateExperimentCommand::class,
            'ab-testing:delete' => DeleteExperimentCommand::class,
            'ab-testing:disable' => DisableExperimentCommand::class,
            'ab-testing:enable' => EnableExperimentCommand::class,
            'ab-testing:history' => ExperimentHistoryCommand::class,
            'ab-testing:list' => ListExperimentsCommand::class,
            'ab-testing:reweight' => ReweightExperimentCommand::class,
            'ab-testing:target' => TargetExperimentCommand::class,
            'ab-testing:update' => UpdateExperimentCommand::class,
        ],
    ],
    'rasuvaeff/yii3-ab-testing-db' => [
        // put before all the names; the migrations read the names from here too
        'tablePrefix' => '',
        'table' => 'ab_experiments',
        'assignmentsTable' => 'ab_assignments',
        'changesTable' => 'ab_experiment_changes',
        // seconds the definitions stay in the PSR-16 cache of the application, 0 reads the table
        // on every request; without a bound cache the table is read on every request too
        'cacheTtl' => 60,
        // null: derived from the name of the table; set it when two databases share a cache
        'cacheKey' => null,
    ],
];
