<?php

declare(strict_types=1);

/**
 * An operator starts, reweights and stops an experiment; the application follows. SQLite in
 * memory, so nothing has to be running. Run: php examples/basic-usage.php
 */

use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\AssignmentContext;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261229000000CreateAbExperiments;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261229000001CreateAbAssignments;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261231000000CreateAbExperimentChanges;
use Yiisoft\Db\Cache\SchemaCache;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Db\Sqlite\Connection;
use Yiisoft\Db\Sqlite\Driver;
use Yiisoft\Test\Support\SimpleCache\MemorySimpleCache;

require __DIR__ . '/../vendor/autoload.php';

// any PSR-16 cache does, such as yiisoft/cache in an application; this one comes with the dev tools
$db = new Connection(new Driver('sqlite::memory:'), new SchemaCache(new MemorySimpleCache()));
$builder = new MigrationBuilder($db, new NullMigrationInformer());
(new M261229000000CreateAbExperiments())->up($builder); // ./yii migrate:up in an application
(new M261229000001CreateAbAssignments())->up($builder);
(new M261231000000CreateAbExperimentChanges())->up($builder);

$experiments = new DbExperimentRepository($db);
$abTesting = new AbTesting($experiments, store: new DbAssignmentStore($db));
$phone = new AssignmentContext(attributes: ['device' => 'phone']);
$show = static function (string $what) use ($abTesting, $phone): void {
    $abTesting->experiments()->reset(); // the middleware does it for every request
    $assignment = $abTesting->assign('checkout', 'user-1', $phone);
    printf("%-28s %-8s %s\n", $what, $assignment->variant, $assignment->reason->value);
};

$experiments->create(new Experiment(
    name: 'checkout',
    variants: ['control' => 0, 'green' => 100],
    fallbackVariant: 'control',
    enabled: false,
    targeting: (new RuleParser())->parse(['type' => 'attribute', 'attribute' => 'device', 'value' => 'phone']),
));
$show('draft');

$experiments->enable('checkout', actor: 'anna');
$show('running');

$experiments->reweight('checkout', ['control' => 99, 'green' => 1]);
$show('new weights, same participant');

$experiments->disable('checkout', actor: 'boris');
$record = $experiments->get('checkout');
$show('stopped');

printf("%s is %s, revision %d\n", $record->experiment->name, $record->state->value, $record->revision);

foreach ($experiments->history('checkout') as $change) {
    printf("%-10s by %-6s revision %d\n", $change->action->value, $change->actor ?? '?', $change->revision);
}
