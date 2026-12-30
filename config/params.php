<?php

declare(strict_types=1);

use Rasuvaeff\Yii3AbTestingDb\Console\CreateExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\DisableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\EnableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ListExperimentsCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ReweightExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\TargetExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\UpdateExperimentCommand;

return [
    'yiisoft/yii-console' => [
        'commands' => [
            'ab-testing:create' => CreateExperimentCommand::class,
            'ab-testing:disable' => DisableExperimentCommand::class,
            'ab-testing:enable' => EnableExperimentCommand::class,
            'ab-testing:list' => ListExperimentsCommand::class,
            'ab-testing:reweight' => ReweightExperimentCommand::class,
            'ab-testing:target' => TargetExperimentCommand::class,
            'ab-testing:update' => UpdateExperimentCommand::class,
        ],
    ],
    'rasuvaeff/yii3-ab-testing-db' => [
        // put before both names; the migrations read the names from here too
        'table_prefix' => '',
        'table' => 'ab_experiments',
        'assignments_table' => 'ab_assignments',
        // seconds the definitions stay in the PSR-16 cache of the application, 0 reads the table
        // on every request; without a bound cache the table is read on every request too
        'cache_ttl' => 60,
        // null: derived from the name of the table; set it when two databases share a cache
        'cache_key' => null,
    ],
];
