<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

use DateTimeZone;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Rasuvaeff\AbTesting\StoredAssignment;
use Rasuvaeff\AbTesting\SystemClock;
use Rasuvaeff\AbTesting\TransferableAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\Internal\ExperimentRow;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

/**
 * Keeps the variant of every subject in a table, so that a signed-in user has the
 * same one on each device. It costs a query per experiment on a page and a row per
 * participant; when a browser is enough, keep the variants in the signed cookie of
 * `rasuvaeff/ab-testing-web` instead.
 *
 * The id of a subject is personal data when it is the id of a user: see
 * {@see forget()}. Rows do not expire by themselves.
 *
 * @api
 */
final readonly class DbAssignmentStore implements TransferableAssignmentStore
{
    private string $table;

    private ClockInterface $clock;

    public function __construct(
        private ConnectionInterface $db,
        ?AbAssignmentsTableName $table = null,
        ?ClockInterface $clock = null,
    ) {
        $this->table = ($table ?? new AbAssignmentsTableName())->value;
        $this->clock = $clock ?? new SystemClock();
    }

    #[\Override]
    public function get(string $experiment, string $subjectId): ?StoredAssignment
    {
        /** @var array{variant: string, salt_fingerprint: string, allocation_id: string}|null $row */
        $row = (new Query($this->db))
            ->select(['variant', 'salt_fingerprint', 'allocation_id'])
            ->from($this->table)
            ->where(['experiment' => $experiment, 'subject_id' => self::subject($subjectId)])
            ->one();

        return $row === null ? null : new StoredAssignment(
            variant: $row['variant'],
            saltFingerprint: $row['salt_fingerprint'],
            allocationId: $row['allocation_id'],
        );
    }

    #[\Override]
    public function put(string $experiment, string $subjectId, StoredAssignment $assignment): void
    {
        $values = [
            'variant' => $assignment->variant,
            'salt_fingerprint' => $assignment->saltFingerprint,
            'allocation_id' => $assignment->allocationId,
            'stored_at' => $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(ExperimentRow::DATE_FORMAT),
        ];
        $this->db->createCommand()->upsert(
            $this->table,
            ['experiment' => $experiment, 'subject_id' => self::subject($subjectId), ...$values],
            $values,
        )->execute();
    }

    /**
     * The rows of `$from` go to `$to` and are deleted: a visitor who has signed in is known
     * by the user id. In an experiment where `$to` has a variant already it stays, and the
     * row of `$from` is deleted all the same.
     *
     * Only the rows that were read are deleted. One that is written for `$from` while the
     * transfer runs, by another tab of the visitor, stays where it is until another
     * transfer takes it or {@see forget()} deletes it.
     *
     * No transaction of its own: every statement may be repeated, so a transfer that was
     * cut off is finished by the next one. Inside a transaction MariaDB refuses a row that
     * a second request of the same visitor has changed since the snapshot (error 1020).
     */
    #[\Override]
    public function transfer(string $from, string $to): void
    {
        if ($from === $to) {
            return;
        }

        /** @var list<array<string, string>> $rows */
        $rows = (new Query($this->db))->from($this->table)->where(['subject_id' => self::subject($from)])->all();
        $to = self::subject($to);

        foreach ($rows as $row) {
            $this->db->createCommand()
                ->upsert($this->table, ['subject_id' => $to] + $row, updateColumns: false)
                ->execute();
            // the whole row is the condition: what has changed since it was read is not it
            $this->db->createCommand()->delete($this->table, $row)->execute();
        }
    }

    /**
     * Deletes everything about a subject, for a request to erase personal data. If the
     * subject comes back, they are drawn again: into the same variant, unless the
     * weights have changed.
     *
     * @return int how many experiments there were
     */
    public function forget(string $subjectId): int
    {
        return $this->db->createCommand()->delete($this->table, ['subject_id' => self::subject($subjectId)])->execute();
    }

    /**
     * PostgreSQL cuts a text at U+0000: the row found would be the one of somebody else.
     */
    private static function subject(string $id): string
    {
        return str_contains($id, "\0") ? throw new InvalidArgumentException('Subject id must not contain U+0000') : $id;
    }

    /**
     * Deletes the assignments of an experiment that is over.
     *
     * @return int how many subjects there were
     */
    public function deleteExperiment(string $experiment): int
    {
        return $this->db->createCommand()->delete($this->table, ['experiment' => $experiment])->execute();
    }
}
