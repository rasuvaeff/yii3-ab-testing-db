<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Internal;

use Psr\Log\LoggerInterface;
use Rasuvaeff\Yii3AbTestingDb\ExperimentChange;
use Rasuvaeff\Yii3AbTestingDb\ExperimentChangeAction;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

/**
 * Who changed which experiment, and what it was then.
 *
 * @internal
 */
final readonly class ChangeLog
{
    public function __construct(
        private ConnectionInterface $db,
        private string $table,
        private LoggerInterface $logger,
    ) {}

    /**
     * Never fails: the change is made already, and the kill switch must not depend on this
     * table. What could not be written goes to the logger.
     *
     * @param array<array-key, mixed> $row the row of the experiment
     * @param string $now in the form of the table
     */
    public function write(ExperimentChangeAction $action, array $row, string $now, ?string $actor): void
    {
        try {
            // inside a transaction of the caller it is a savepoint: PostgreSQL refuses
            // everything after a failed statement otherwise
            $this->db->transaction(fn(): int => $this->db->createCommand()->insert($this->table, [
                'experiment' => $row['name'],
                'action' => $action->value,
                'actor' => self::actor($actor),
                'changed_at' => $now,
                'revision' => $row['revision'],
                'state' => $row['state'],
                'variants' => $row['variants'],
                'fallback_variant' => $row['fallback_variant'],
                'salt' => $row['salt'],
                'targeting' => $row['targeting'],
            ])->execute());
        } catch (Throwable $failure) {
            $this->missed((string) $row['name'], $action, $failure);
        }
    }

    /**
     * The change is made, and this is the only trace of it.
     */
    public function missed(string $name, ExperimentChangeAction $action, Throwable $failure): void
    {
        $this->logger->error(
            'Experiment "{name}" is {action}, but the change is not in its history: {reason}',
            ['name' => $name, 'action' => $action->value, 'reason' => $failure->getMessage()],
        );
    }

    /**
     * @param positive-int $limit
     *
     * @return list<ExperimentChange> the last one first
     */
    public function read(string $experiment, int $limit): array
    {
        $changes = [];
        $rows = (new Query($this->db))
            ->from($this->table)
            ->where(['experiment' => $experiment])
            ->orderBy(['id' => SORT_DESC])
            ->limit($limit)
            ->all();

        /** @var array{experiment: string, action: string, actor: ?string, state: string, variants: string, fallback_variant: string, salt: string, targeting: ?string} $row */
        foreach ($rows as $row) {
            $changes[] = new ExperimentChange(
                experiment: $row['experiment'],
                action: ExperimentChangeAction::from($row['action']),
                actor: $row['actor'],
                changedAt: ExperimentRow::time($row, 'changed_at'),
                revision: ExperimentRow::number($row),
                state: $row['state'],
                definition: [
                    'variants' => $row['variants'],
                    'fallback_variant' => $row['fallback_variant'],
                    'salt' => $row['salt'],
                    'targeting' => $row['targeting'],
                ],
            );
        }

        return $changes;
    }

    /**
     * The text the caller gave, made to fit the column on every server: no broken UTF-8, no
     * control characters, 64 characters.
     */
    private static function actor(?string $actor): ?string
    {
        /** @var string $text */
        $text = json_decode(json_encode($actor ?? '', JSON_INVALID_UTF8_IGNORE | JSON_THROW_ON_ERROR));
        $text = trim(str_replace([...range("\x00", "\x1F"), "\x7F"], ' ', $text));
        // may be empty, so it is always found and at the start
        preg_match('/.{0,64}/u', $text, $fitting);
        $text = rtrim($fitting[0] ?? '');

        return $text === '' ? null : $text;
    }
}
