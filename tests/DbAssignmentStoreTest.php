<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use DateTimeImmutable;
use InvalidArgumentException;
use Rasuvaeff\AbTesting\AbTesting;
use Rasuvaeff\AbTesting\AssignmentSource;
use Rasuvaeff\AbTesting\ConfigExperimentProvider;
use Rasuvaeff\AbTesting\StoredAssignment;
use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\BeforeStatement;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use RuntimeException;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;
use Yiisoft\Test\Support\Clock\StaticClock;

#[Test]
#[Covers(DbAssignmentStore::class)]
final class DbAssignmentStoreTest
{
    private ConnectionInterface $db;

    private DbAssignmentStore $store;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->db = Database::migrated();
        $this->store = new DbAssignmentStore($this->db);
    }

    public function keepsOneAssignmentPerSubjectAndExperiment(): void
    {
        $this->store->put('checkout', 'user-1', self::assignment('green'));
        $this->store->put('checkout', 'user-2', self::assignment('control'));
        $this->store->put('search', 'user-1', self::assignment('new'));
        $this->store->put('checkout', 'user-1', new StoredAssignment('blue', 'fedcba9876543210', '0000000000000000'));

        Assert::equals($this->store->get('checkout', 'user-1'), new StoredAssignment('blue', 'fedcba9876543210', '0000000000000000'));
        Assert::equals($this->store->get('checkout', 'user-2'), self::assignment('control'));
        Assert::equals($this->store->get('search', 'user-1'), self::assignment('new'));
        Assert::null($this->store->get('search', 'user-2'));
        Assert::null($this->store->get('checkout', 'user-3'));
    }

    /**
     * MySQL and MariaDB would take these for one subject under their default collation.
     */
    public function subjectsAreToldApartByteForByte(): void
    {
        $subjects = ['User-1', 'user-1', 'user-1 ', 'üser-1', 'user–1', str_repeat('я', 95)];

        foreach ($subjects as $number => $subject) {
            $this->store->put('checkout', $subject, self::assignment('v' . $number));
        }

        foreach ($subjects as $number => $subject) {
            Assert::same($this->store->get('checkout', $subject)?->variant, 'v' . $number);
        }

        Assert::same($this->store->forget('USER-1'), 0);
        Assert::same($this->store->forget('user-1'), 1);
        Assert::notNull($this->store->get('checkout', 'User-1'));
    }

    public function aVisitorWhoSignsInKeepsTheVariants(): void
    {
        $this->store->put('checkout', 'guest', self::assignment('green'));
        $this->store->put('search', 'guest', self::assignment('new'));
        $this->store->put('search', 'user-1', self::assignment('old'));
        $this->store->put('delivery', 'other', self::assignment('fast'));
        $this->store->transfer('guest', 'user-1');

        Assert::equals($this->store->get('checkout', 'user-1'), self::assignment('green'));
        // what the user had is not replaced
        Assert::equals($this->store->get('search', 'user-1'), self::assignment('old'));
        Assert::null($this->store->get('checkout', 'guest'));
        Assert::null($this->store->get('search', 'guest'));
        // someone else is not touched
        Assert::notNull($this->store->get('delivery', 'other'));
        Assert::null($this->store->get('delivery', 'user-1'));

        // the page was opened twice
        $this->store->transfer('guest', 'user-1');
        Assert::equals($this->store->get('checkout', 'user-1'), self::assignment('green'));
    }

    /**
     * The visitor has another tab open, and it is given a variant while the sign-in copies
     * the rows it has read. What was not read was not copied: deleting it would lose it.
     */
    public function aTransferDeletesOnlyTheRowsItHasCopied(): void
    {
        $this->store->put('checkout', 'guest', self::assignment('green'));
        $this->store->put('delivery', 'guest', self::assignment('fast'));
        $this->store->put('delivery', 'other', self::assignment('fast'));
        // the rows are read, none is copied yet
        BeforeStatement::of($this->db, 'INSERT', function (): void {
            $this->store->put('search', 'guest', self::assignment('new'));
            $this->store->put('delivery', 'guest', self::assignment('slow'));
        });

        $this->store->transfer('guest', 'user-1');

        Assert::equals($this->store->get('checkout', 'user-1'), self::assignment('green'));
        Assert::equals($this->store->get('delivery', 'user-1'), self::assignment('fast'));
        Assert::null($this->store->get('search', 'user-1'));
        Assert::null($this->store->get('checkout', 'guest'));
        // it appeared after the read
        Assert::equals($this->store->get('search', 'guest'), self::assignment('new'));
        // it is not the row that was read any more
        Assert::equals($this->store->get('delivery', 'guest'), self::assignment('slow'));
        Assert::equals($this->store->get('delivery', 'other'), self::assignment('fast'));

        // the next request of the visitor takes the rest
        $this->store->transfer('guest', 'user-1');

        Assert::equals($this->store->get('search', 'user-1'), self::assignment('new'));
        Assert::equals($this->store->get('delivery', 'user-1'), self::assignment('fast'));
        Assert::same($this->store->forget('guest'), 0);
    }

    /**
     * MariaDB refuses a write inside a transaction to a row that another request of the
     * same visitor has changed since the snapshot: the page after the sign-in would fail.
     */
    public function aTransferOpensNoTransaction(): void
    {
        $this->store->put('checkout', 'guest', self::assignment('green'));
        $open = [];
        BeforeStatement::of($this->db, 'INSERT', function () use (&$open): void {
            $open[] = $this->db->getTransaction();
        });

        $this->store->transfer('guest', 'user-1');

        Assert::same($open, [null]);
    }

    #[DataProvider('zeroByteProvider')]
    public function aZeroByteIsRefusedByTheStoreItself(\Closure $use): void
    {
        $this->store->put('checkout', 't1', self::assignment('green'));

        try {
            $use($this->store);
            Assert::fail('PostgreSQL would take the row of somebody else');
        } catch (InvalidArgumentException $failure) {
            Assert::same($failure->getMessage(), 'Subject id must not contain U+0000');
        }

        Assert::equals($this->store->get('checkout', 't1'), self::assignment('green'));
    }

    public static function zeroByteProvider(): iterable
    {
        yield 'get' => [static fn(DbAssignmentStore $store): mixed => $store->get('checkout', "t1\x00a")];
        yield 'put' => [static fn(DbAssignmentStore $store): mixed => $store->put('checkout', "t1\x00a", self::assignment('control'))];
        yield 'forget' => [static fn(DbAssignmentStore $store): mixed => $store->forget("t1\x00a")];
        yield 'transfer from' => [static fn(DbAssignmentStore $store): mixed => $store->transfer("t1\x00a", 'user-1')];
        yield 'transfer to' => [static fn(DbAssignmentStore $store): mixed => $store->transfer('t1', "user-1\x00a")];
    }

    /**
     * PostgreSQL cuts a text at U+0000: two subjects would share a row. The core refuses
     * such an id before the store is asked.
     */
    public function aSubjectWithAZeroByteNeverReachesTheTable(): void
    {
        $abTesting = new AbTesting(
            experiments: new ConfigExperimentProvider([
                'checkout' => ['variants' => ['control' => 1, 'green' => 1], 'fallbackVariant' => 'control'],
            ]),
            store: $this->store,
        );
        $refused = [];

        foreach (["t1\0001", "\0", "t1\0"] as $subject) {
            try {
                $abTesting->assign('checkout', $subject);
            } catch (InvalidArgumentException $failure) {
                $refused[] = $failure->getMessage();
            }
        }

        Assert::same($refused, array_fill(0, 3, 'Subject id must not contain U+0000'));
        Assert::same((new Query($this->db))->from('ab_assignments')->count(), 0);
    }

    public function aTransferToOneselfLosesNothing(): void
    {
        $this->store->put('checkout', 'user-1', self::assignment('green'));
        $this->store->transfer('user-1', 'user-1');

        Assert::notNull($this->store->get('checkout', 'user-1'));
    }

    /**
     * A conflict must not be a failed statement: PostgreSQL would refuse the rest of the
     * transaction, and the sign-in with it.
     */
    public function aTransferWorksInsideATransactionAndGoesBackWithIt(): void
    {
        $this->store->put('checkout', 'guest', self::assignment('green'));
        $this->store->put('checkout', 'user-1', self::assignment('control'));
        $this->store->put('search', 'guest', self::assignment('new'));

        try {
            $this->db->transaction(function (): void {
                $this->store->transfer('guest', 'user-1');
                Assert::equals($this->store->get('checkout', 'user-1'), self::assignment('control'));
                Assert::equals($this->store->get('search', 'user-1'), self::assignment('new'));

                throw new RuntimeException('The sign-in has failed');
            });
        } catch (RuntimeException $failure) {
            Assert::same($failure->getMessage(), 'The sign-in has failed');
        }

        Assert::notNull($this->store->get('checkout', 'guest'));
        Assert::null($this->store->get('search', 'user-1'));
    }

    public function forgetsASubjectOrAnExperiment(): void
    {
        foreach (['checkout', 'search'] as $experiment) {
            $this->store->put($experiment, 'user-1', self::assignment('green'));
            $this->store->put($experiment, 'user-2', self::assignment('green'));
        }

        Assert::same($this->store->forget('user-1'), 2);
        Assert::null($this->store->get('checkout', 'user-1'));
        Assert::same($this->store->deleteExperiment('checkout'), 1);
        Assert::null($this->store->get('checkout', 'user-2'));
        Assert::notNull($this->store->get('search', 'user-2'));
    }

    public function writesWhenItWasStored(): void
    {
        $store = new DbAssignmentStore($this->db, clock: new StaticClock(new DateTimeImmutable('2026-12-29 12:00:00.5 +03:00')));
        $store->put('checkout', 'user-1', self::assignment('green'));

        Assert::same((new Query($this->db))->select('stored_at')->from('ab_assignments')->scalar(), '2026-12-29 09:00:00.500000');
    }

    public function theTableIsTheOneOfItsName(): void
    {
        $this->db->createCommand('CREATE TABLE shop_assignments AS SELECT * FROM ab_assignments')->execute();
        $this->db->createCommand('CREATE UNIQUE INDEX shop_assignments_uq ON shop_assignments (experiment, subject_id)')->execute();
        $store = new DbAssignmentStore($this->db, new AbAssignmentsTableName('shop_assignments'));
        $store->put('checkout', 'user-1', self::assignment('green'));

        Assert::notNull($store->get('checkout', 'user-1'));
        Assert::null($this->store->get('checkout', 'user-1'));
    }

    /**
     * What the store is for: new weights move nobody who is already in.
     */
    public function aParticipantStaysWhenTheWeightsChange(): void
    {
        $abTesting = fn(int $control, int $green): AbTesting => new AbTesting(
            experiments: new ConfigExperimentProvider([
                'checkout' => ['variants' => ['control' => $control, 'green' => $green], 'fallbackVariant' => 'control'],
            ]),
            store: $this->store,
        );
        $before = $abTesting(0, 1)->assign('checkout', 'user-1');
        $after = $abTesting(99, 1)->assign('checkout', 'user-1');

        Assert::same([$before->variant, $after->variant], ['green', 'green']);
        Assert::same($after->source, AssignmentSource::CarriedOver);
    }

    private static function assignment(string $variant): StoredAssignment
    {
        return new StoredAssignment($variant, '0123456789abcdef', 'aaaaaaaaaaaaaaaa');
    }
}
