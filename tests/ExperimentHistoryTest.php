<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use Closure;
use DateTimeImmutable;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentChangesTableName;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\Exception\ExperimentAlreadyExistsException;
use Rasuvaeff\Yii3AbTestingDb\Exception\ExperimentNotFoundException;
use Rasuvaeff\Yii3AbTestingDb\Exception\ExperimentRunningException;
use Rasuvaeff\Yii3AbTestingDb\Exception\RevisionConflictException;
use Rasuvaeff\Yii3AbTestingDb\ExperimentChange;
use Rasuvaeff\Yii3AbTestingDb\ExperimentChangeAction;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Rasuvaeff\Yii3AbTestingDb\Internal\ChangeLog;
use Rasuvaeff\Yii3AbTestingDb\Migration\M261231000000CreateAbExperimentChanges;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\BeforeStatement;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\RecordingCache;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Migration\Informer\NullMigrationInformer;
use Yiisoft\Db\Migration\MigrationBuilder;
use Yiisoft\Test\Support\Clock\StaticClock;
use Yiisoft\Test\Support\Log\SimpleLogger;

/**
 * Who changed what, and the end of an experiment.
 */
#[Test]
#[Covers(ChangeLog::class)]
#[Covers(DbExperimentRepository::class)]
#[Covers(ExperimentChange::class)]
final class ExperimentHistoryTest
{
    private const string RULE = '{"type":"share","salt":"page","from":0,"to":5000}';

    private ConnectionInterface $db;

    private DbExperimentRepository $repository;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->db = Database::migrated();
        $this->repository = new DbExperimentRepository($this->db, clock: new StaticClock(new DateTimeImmutable('2026-12-31 15:00:00.25 +03:00')));
    }

    public function everyChangeIsKeptWithWhatTheRowWasAfterIt(): void
    {
        $this->repository->create(self::experiment(enabled: false), 'anna');
        $this->repository->enable('checkout', actor: 'boris');
        $this->repository->reweight('checkout', ['control' => 20, 'green' => 80], actor: 'boris');
        $this->repository->target('checkout', (new RuleParser())->parse(json_decode(self::RULE, associative: true)), actor: 'anna');
        $this->repository->disable('checkout');
        $this->repository->update(new Experiment('checkout', ['control' => 1, 'red' => 1], 'red', enabled: false, salt: 'round-2'), 5, 'deploy');
        $this->repository->delete('checkout', 6, 'anna');
        $this->repository->create(new Experiment('other', ['control' => 1], 'control'));

        $half = '{"control":50,"green":50}';
        $more = '{"control":20,"green":80}';
        $history = $this->repository->history('checkout');

        Assert::same(array_map(
            static fn(ExperimentChange $change): array => [
                $change->action, $change->actor, $change->revision, $change->state, ...array_values($change->definition),
            ],
            $history,
        ), [
            [ExperimentChangeAction::Deleted, 'anna', 6, 'stopped', '{"control":1,"red":1}', 'red', 'round-2', null],
            [ExperimentChangeAction::Updated, 'deploy', 6, 'stopped', '{"control":1,"red":1}', 'red', 'round-2', null],
            [ExperimentChangeAction::Disabled, null, 5, 'stopped', $more, 'control', 'checkout', self::RULE],
            [ExperimentChangeAction::Targeted, 'anna', 4, 'running', $more, 'control', 'checkout', self::RULE],
            [ExperimentChangeAction::Reweighted, 'boris', 3, 'running', $more, 'control', 'checkout', null],
            [ExperimentChangeAction::Enabled, 'boris', 2, 'running', $half, 'control', 'checkout', null],
            [ExperimentChangeAction::Created, 'anna', 1, 'draft', $half, 'control', 'checkout', null],
        ]);
        Assert::same($history[0]->experiment, 'checkout');
        Assert::same($history[0]->changedAt->format('Y-m-d\TH:i:s.uP'), '2026-12-31T12:00:00.250000+00:00');
        Assert::same(array_keys($history[0]->definition), ['variants', 'fallback_variant', 'salt', 'targeting']);
        Assert::equals($this->repository->history('checkout', 2), \array_slice($history, 0, 2));
        Assert::same($this->repository->history('gone'), []);
    }

    public function theLastFiftyAreGivenByDefault(): void
    {
        $this->repository->create(self::experiment());

        for ($n = 0; $n < 50; ++$n) {
            $this->repository->enable('checkout');
        }

        Assert::count($this->repository->history('checkout'), 50);
        Assert::count($this->repository->history('checkout', 60), 51);
    }

    public function aRefusedChangeIsNotInTheHistory(): void
    {
        $this->repository->create(self::experiment());

        foreach ([
            RevisionConflictException::class => fn(): mixed => $this->repository->disable('checkout', 7),
            ExperimentAlreadyExistsException::class => fn(): mixed => $this->repository->create(self::experiment()),
            ExperimentNotFoundException::class => fn(): mixed => $this->repository->enable('gone'),
        ] as $expected => $change) {
            try {
                $change();
                Assert::fail('Not refused');
            } catch (\RuntimeException $refusal) {
                Assert::same($refusal::class, $expected);
            }
        }

        Assert::count($this->repository->history('checkout'), 1);
        Assert::same($this->repository->history('gone'), []);
    }

    /**
     * The column takes 64 characters of valid text on every server, and a console shows it.
     */
    #[DataProvider('actorsProvider')]
    public function theActorIsMadeToFit(?string $given, ?string $kept): void
    {
        $this->repository->create(self::experiment(), $given);

        Assert::same($this->repository->history('checkout')[0]->actor, $kept);
    }

    public static function actorsProvider(): iterable
    {
        yield 'nobody' => [null, null];
        yield 'empty' => ['', null];
        yield 'blank' => [" \n\t", null];
        yield 'spaces around' => [' anna  ', 'anna'];
        yield 'a name' => ['Анна 🙂', 'Анна 🙂'];
        yield 'as long as the column' => [str_repeat('ж', 64), str_repeat('ж', 64)];
        yield 'too long' => [str_repeat('ж', 65), str_repeat('ж', 64)];
        yield 'cut at a space' => [str_repeat('a', 63) . ' b', str_repeat('a', 63)];
        yield 'U+0000 and an escape sequence' => ["an\0na\e[31m\x7F", 'an na [31m'];
        yield 'broken UTF-8' => ["anna\xC3", 'anna'];
    }

    /**
     * The kill switch does not depend on the table of changes: an application that has not run
     * the migration yet stops a test all the same.
     */
    public function withoutTheTableAChangeIsMadeAndReported(): void
    {
        $this->repository->create(self::experiment());
        $this->db->createCommand()->dropTable('ab_experiment_changes')->execute();
        $log = new SimpleLogger();
        $repository = new DbExperimentRepository($this->db, logger: $log);
        $record = $repository->disable('checkout', actor: 'anna');

        Assert::instanceOf($record, ExperimentRecord::class);
        Assert::same($record->state, ExperimentState::Stopped);
        Assert::same($this->repository->get('checkout')->state, ExperimentState::Stopped);
        Assert::count($log->getMessages(), 1);
        Assert::same($log->getMessages()[0]['level'], 'error');
        Assert::string($log->getMessages()[0]['message'])->contains('Experiment "checkout" is disabled, but the change is not in its history: ');
        Assert::same(array_keys($log->getMessages()[0]['context']), ['name', 'action', 'reason']);
        Assert::string($log->getMessages()[0]['context']['reason'])->contains('ab_experiment_changes');
    }

    /**
     * The caller gets the failure, and must not be the only one who knows of the change.
     */
    public function aChangeThatCannotBeReadAgainIsReported(): void
    {
        $this->repository->create(self::experiment());
        $log = new SimpleLogger();
        $repository = new DbExperimentRepository($this->db, logger: $log);
        BeforeStatement::of($this->db, 'UPDATE', function (): void {
            BeforeStatement::of($this->db, 'SELECT', static fn() => throw new \RuntimeException('server has gone away'));
        });

        try {
            $repository->disable('checkout');
            Assert::true(actual: false, message: 'disable() should have failed');
        } catch (\RuntimeException $failure) {
            Assert::same($failure->getMessage(), 'server has gone away');
        }

        Assert::same($this->repository->get('checkout')->state, ExperimentState::Stopped);
        Assert::count($this->repository->history('checkout'), 1);
        Assert::same($log->getMessages(), [[
            'level' => 'error',
            'message' => 'Experiment "checkout" is disabled, but the change is not in its history: server has gone away',
            'context' => ['name' => 'checkout', 'action' => 'disabled', 'reason' => 'server has gone away'],
        ]]);
    }

    public function aLoggerThatFailsBreaksNothing(): void
    {
        $this->repository->create(self::experiment());
        $this->repository->create(new Experiment('broken', ['control' => 1], 'control'));
        $this->db->createCommand()->update('ab_experiments', ['variants' => 'nonsense'], ['name' => 'broken'])->execute();
        $this->db->createCommand()->dropTable('ab_experiment_changes')->execute();
        $log = new class extends \Psr\Log\AbstractLogger {
            public int $asked = 0;

            #[\Override]
            public function log(mixed $level, string|\Stringable $message, array $context = []): never
            {
                ++$this->asked;

                throw new \RuntimeException('no space left on device');
            }
        };
        $repository = new DbExperimentRepository($this->db, logger: $log);

        Assert::count($repository->getExperiments(), 1);
        Assert::instanceOf($repository->disable('checkout'), ExperimentRecord::class);
        $repository->delete('checkout');
        Assert::count($this->repository->list(), 1);
        Assert::same($log->asked, 3);
    }

    /**
     * PostgreSQL refuses everything after a failed statement of a transaction.
     */
    public function aHistoryThatFailsDoesNotBreakTheTransactionOfTheCaller(): void
    {
        $this->repository->create(self::experiment());
        $this->db->createCommand()->dropTable('ab_experiment_changes')->execute();

        $this->db->transaction(function (): void {
            $this->repository->disable('checkout');
            $this->repository->reweight('checkout', ['control' => 1, 'green' => 3]);
        });

        Assert::same($this->repository->get('checkout')->revision, 3);
        Assert::same($this->repository->get('checkout')->experiment->variants, ['control' => 1, 'green' => 3]);
    }

    public function aChangeThatIsRolledBackLeavesNoHistory(): void
    {
        $this->repository->create(self::experiment());
        $transaction = $this->db->beginTransaction();
        $this->repository->disable('checkout');
        $transaction->rollBack();

        Assert::same(array_map(
            static fn(ExperimentChange $change): ExperimentChangeAction => $change->action,
            $this->repository->history('checkout'),
        ), [ExperimentChangeAction::Created]);
    }

    /**
     * The transaction of the history is not one of the caller: the cache stays on.
     */
    public function theHistoryDoesNotTurnTheCacheOff(): void
    {
        $cache = new RecordingCache();
        $repository = new DbExperimentRepository($this->db, cache: $cache);
        $repository->create(self::experiment(enabled: false));
        $repository->getExperiments();
        Assert::count($cache->values, 1);
        $repository->delete('checkout');

        Assert::same($cache->values, []);
        Assert::same($repository->getExperiments(), []);
    }

    public function theTableIsTheOneOfItsName(): void
    {
        $name = new AbExperimentChangesTableName('shop_changes');
        (new M261231000000CreateAbExperimentChanges($name))->up(new MigrationBuilder($this->db, new NullMigrationInformer()));
        $repository = new DbExperimentRepository($this->db, changesTable: $name);
        $repository->create(self::experiment());

        Assert::count($repository->history('checkout'), 1);
        Assert::same($this->repository->history('checkout'), []);
    }

    #[DataProvider('statesProvider')]
    public function anExperimentThatIsNotRunningIsDeleted(Closure $prepare): void
    {
        $this->repository->create(self::experiment(enabled: false));
        $this->repository->create(new Experiment('other', ['control' => 1], 'control', enabled: false));
        $prepare($this->repository, $this->db);

        $this->repository->delete('checkout');

        Assert::same(array_map(static fn(ExperimentRecord $record): string => $record->experiment->name, $this->repository->list()), ['other']);
        Assert::same($this->repository->history('checkout')[0]->action, ExperimentChangeAction::Deleted);
    }

    public static function statesProvider(): iterable
    {
        yield 'draft' => [static function (): void {}];
        yield 'stopped' => [static function (DbExperimentRepository $repository): void {
            $repository->enable('checkout');
            $repository->disable('checkout');
        }];
        yield 'a row that is not valid' => [static function (DbExperimentRepository $repository, ConnectionInterface $db): void {
            $db->createCommand()->update('ab_experiments', ['variants' => 'x', 'state' => 'paused'], ['name' => 'checkout'])->execute();
        }];
    }

    #[DataProvider('refusalsProvider')]
    public function aDeletionIsRefused(string $name, ?int $revision, string $exception, string $message): void
    {
        $this->repository->create(self::experiment());
        $this->repository->create(new Experiment('draft', ['control' => 1], 'control', enabled: false));

        try {
            $this->repository->delete($name, $revision);
            Assert::fail('Not refused');
        } catch (\RuntimeException $refusal) {
            Assert::same([$refusal::class, $refusal->getMessage()], [$exception, $message]);
        }

        Assert::count($this->repository->list(), 2);
        Assert::count($this->repository->history('checkout'), 1);
    }

    public static function refusalsProvider(): iterable
    {
        $running = 'Experiment "checkout" is running: stop it before it is deleted';
        yield 'running' => ['checkout', null, ExperimentRunningException::class, $running];
        yield 'running at this revision' => ['checkout', 1, ExperimentRunningException::class, $running];
        yield 'running at another revision' => ['checkout', 2, RevisionConflictException::class, 'Experiment "checkout" is not at revision 2'];
        yield 'a draft at another revision' => ['draft', 2, RevisionConflictException::class, 'Experiment "draft" is not at revision 2'];
        yield 'not there' => ['gone', null, ExperimentNotFoundException::class, 'There is no experiment "gone"'];
    }

    /**
     * The condition is in the statement: what was read before does not decide.
     */
    public function anExperimentThatIsStartedInThatMomentIsNotDeleted(): void
    {
        $this->repository->create(self::experiment(enabled: false));
        BeforeStatement::of($this->db, 'DELETE', function (): void {
            $this->repository->enable('checkout');
        });
        Expect::exception(ExperimentRunningException::class);

        $this->repository->delete('checkout');
    }

    private static function experiment(bool $enabled = true): Experiment
    {
        return new Experiment(name: 'checkout', variants: ['control' => 50, 'green' => 50], fallbackVariant: 'control', enabled: $enabled);
    }
}
