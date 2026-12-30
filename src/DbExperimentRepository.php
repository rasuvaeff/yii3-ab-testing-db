<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Psr\SimpleCache\CacheInterface;
use Rasuvaeff\AbTesting\Exception\InvalidExperimentException;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\ExperimentProvider;
use Rasuvaeff\AbTesting\SystemClock;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\AbTesting\Targeting\TargetingRule;
use Rasuvaeff\Yii3AbTestingDb\Exception\ExperimentAlreadyExistsException;
use Rasuvaeff\Yii3AbTestingDb\Exception\ExperimentNotFoundException;
use Rasuvaeff\Yii3AbTestingDb\Exception\RevisionConflictException;
use Rasuvaeff\Yii3AbTestingDb\Internal\ExperimentRow;
use Rasuvaeff\Yii3AbTestingDb\Internal\Settings;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Expression\Expression;
use Yiisoft\Db\Query\Query;
use Yiisoft\Db\Transaction\TransactionInterface;

/**
 * Experiments in a table: the application reads them through
 * {@see ExperimentProvider}, and an operator changes them while it runs.
 *
 * With a cache a change made here is seen at once. Another process, or a reader that
 * was in the middle of filling the cache, may go on with the previous definition for
 * `$cacheTtl` seconds. A change made inside a transaction of the caller turns the cache
 * off for `$cacheTtl` seconds instead: nobody here knows when it is committed.
 *
 * A row that is not a valid experiment is left out of what the application reads, so
 * the other experiments go on, and is reported: {@see list()}, {@see get()}, the logger.
 *
 * @api
 */
final readonly class DbExperimentRepository implements ExperimentProvider
{
    /** A draft stays a draft; whatever else the row says, the experiment is stopped. */
    private const string SWITCHED_OFF = "CASE WHEN [[state]] = 'draft' THEN 'draft' ELSE 'stopped' END";

    private string $table;

    private ExperimentRow $row;

    private string $cacheKey;

    private const int MYSQL_DUPLICATE = 1062;

    private string $changingKey;

    private ClockInterface $clock;

    private LoggerInterface $logger;

    /**
     * @param ?RuleParser $rules needed when targeting uses rules of the application
     * @param ?string $cacheKey null derives it from the name of the table; give one when two
     *     databases with the same table share the cache. Not empty and without `{}()/\@:`:
     *     a cache refuses such a key, and a cache that refuses is taken for one that is down
     * @param ?LoggerInterface $logger told about every row that is left out
     */
    public function __construct(
        private ConnectionInterface $db,
        ?AbExperimentsTableName $table = null,
        ?RuleParser $rules = null,
        private ?CacheInterface $cache = null,
        private int $cacheTtl = 60,
        ?string $cacheKey = null,
        ?ClockInterface $clock = null,
        ?LoggerInterface $logger = null,
    ) {
        if ($cacheKey !== null && !Settings::isCacheKey($cacheKey)) {
            throw new InvalidArgumentException(sprintf('Cache key must not be empty or hold any of {}()/\\@:, got "%s"', $cacheKey));
        }

        $this->table = ($table ?? new AbExperimentsTableName())->value;
        $this->row = new ExperimentRow($rules ?? new RuleParser());
        // rows are cached and not objects, so an update of the library finds nothing it cannot read
        $this->cacheKey = $cacheKey ?? 'ab-testing.experiments.' . substr(hash('sha256', $this->table), 0, 16);
        // of a fixed length, whatever the key is: a cache has to take 64 characters and no more
        $this->changingKey = 'ab-testing.changing.' . substr(hash('sha256', $this->cacheKey), 0, 16);
        $this->clock = $clock ?? new SystemClock();
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Without the rows that are not valid experiments: each of them is logged as an error,
     * and the application takes its experiment for an unknown one.
     *
     * @return list<Experiment>
     */
    #[\Override]
    public function getExperiments(): array
    {
        $experiments = [];

        /** @var mixed $row */
        foreach ($this->currentRows() as $row) {
            // what is in the cache may have been put there by anything
            $record = $this->row->read(\is_array($row) ? $row : []);

            if ($record instanceof InvalidExperimentRecord) {
                $this->logger->error(
                    'Row "{name}" in the table of experiments is not a valid experiment and is left out: {reason}',
                    ['name' => $record->name, 'reason' => $record->reason],
                );

                continue;
            }

            $experiments[] = $record->experiment;
        }

        return $experiments;
    }

    /**
     * @return list<ExperimentRecord|InvalidExperimentRecord> every row by name, never from the cache
     */
    public function list(): array
    {
        return array_map($this->row->read(...), $this->rows());
    }

    /**
     * @throws ExperimentNotFoundException
     * @throws InvalidExperimentException when the row is not a valid experiment; the message tells why
     */
    public function get(string $name): ExperimentRecord
    {
        return $this->row->decode($this->stored($name));
    }

    /**
     * An enabled experiment starts at once, a disabled one is a draft.
     *
     * @throws ExperimentAlreadyExistsException
     * @throws InvalidExperimentException when the targeting would not be read back
     */
    public function create(Experiment $experiment): ExperimentRecord
    {
        $now = $this->now();
        $state = $experiment->enabled ? ExperimentState::Running : ExperimentState::Draft;

        try {
            // inside a transaction of the caller it is a savepoint: PostgreSQL refuses
            // everything after a failed statement otherwise
            $this->db->transaction(fn(): int => $this->db->createCommand()->insert($this->table, [
                'name' => $experiment->name,
                'state' => $state->value,
                ...$this->row->encode($experiment),
                'revision' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute());
        } catch (IntegrityException $failure) {
            // a lock wait timeout or a text the table cannot hold comes as this exception too
            // inside a transaction of the caller the row of somebody else may be out of sight: then the server names the duplicate
            throw ($failure->errorInfo[1] ?? null) === self::MYSQL_DUPLICATE || $this->exists($experiment->name)
                ? new ExperimentAlreadyExistsException(
                    message: sprintf('Experiment "%s" already exists', $experiment->name),
                    previous: $failure,
                )
                : $failure;
        }

        $this->changed();

        return $this->get($experiment->name);
    }

    /**
     * Replaces the definition, the switch included, whatever the row holds now: this is
     * how a row that is not valid is repaired. What the definition leaves out takes its
     * default and not the value of the row: without the salt every subject is drawn again.
     *
     * @throws ExperimentNotFoundException
     * @throws InvalidExperimentException when the targeting would not be read back
     * @throws RevisionConflictException when the experiment is not at this revision any more
     */
    public function update(Experiment $experiment, int $expectedRevision): ExperimentRecord
    {
        $stored = $this->stored($experiment->name);
        $now = $this->now();
        $columns = [
            'state' => $experiment->enabled ? ExperimentState::Running->value : new Expression(self::SWITCHED_OFF),
            ...$this->row->encode($experiment),
            'revision' => $expectedRevision + 1,
            'updated_at' => $now,
        ];

        if (!ExperimentRow::date($stored, 'created_at') instanceof DateTimeImmutable) {
            // nobody knows it any more, and the row has to be readable again
            $columns['created_at'] = $now;
        }

        $affected = $this->db->createCommand()->update(
            table: $this->table,
            columns: $columns,
            condition: ['name' => $experiment->name, 'revision' => $expectedRevision],
        )->execute();

        if ($affected !== 1) {
            throw self::conflict($experiment->name, $expectedRevision);
        }

        $this->changed();

        return $this->get($experiment->name);
    }

    /**
     * One statement that does not read the definition, so it works on a row that is not
     * valid too.
     *
     * @param ?int $expectedRevision null: whatever it is now, and then the switch is never refused
     *
     * @return ExperimentRecord|InvalidExperimentRecord the latter when the row is not a valid
     *     experiment: it is switched all the same
     *
     * @throws ExperimentNotFoundException
     * @throws RevisionConflictException
     */
    public function enable(string $name, ?int $expectedRevision = null): ExperimentRecord|InvalidExperimentRecord
    {
        return $this->switch($name, $expectedRevision, ExperimentState::Running->value);
    }

    /**
     * Everyone sees the fallback variant, and the report does not count them. One
     * statement that does not read the definition, so it works on a row that is not
     * valid too.
     *
     * @param ?int $expectedRevision null: whatever it is now, and then the switch is never refused
     *
     * @return ExperimentRecord|InvalidExperimentRecord the latter when the row is not a valid
     *     experiment: it is switched all the same
     *
     * @throws ExperimentNotFoundException
     * @throws RevisionConflictException
     */
    public function disable(string $name, ?int $expectedRevision = null): ExperimentRecord|InvalidExperimentRecord
    {
        return $this->switch($name, $expectedRevision, new Expression(self::SWITCHED_OFF));
    }

    /**
     * @param array<array-key, mixed> $variants name => weight
     * @param ?int $expectedRevision null: the revision that is read here; a change made by
     *     somebody else in that moment is still a conflict
     *
     * @throws ExperimentNotFoundException
     * @throws InvalidExperimentException when the weights are wrong, or the row is not a valid
     *     experiment: replace it with {@see update()}
     * @throws RevisionConflictException
     */
    public function reweight(string $name, array $variants, ?int $expectedRevision = null): ExperimentRecord
    {
        return $this->change($name, $expectedRevision, static fn(Experiment $experiment): Experiment => new Experiment(
            name: $experiment->name,
            variants: $variants,
            fallbackVariant: $experiment->fallbackVariant,
            enabled: $experiment->enabled,
            salt: $experiment->salt,
            targeting: $experiment->targeting,
        ));
    }

    /**
     * @param ?TargetingRule $targeting null opens the experiment to everyone
     * @param ?int $expectedRevision null: the revision that is read here; a change made by
     *     somebody else in that moment is still a conflict
     *
     * @throws ExperimentNotFoundException
     * @throws InvalidExperimentException when the row is not a valid experiment: replace it
     *     with {@see update()}
     * @throws RevisionConflictException
     */
    public function target(string $name, ?TargetingRule $targeting, ?int $expectedRevision = null): ExperimentRecord
    {
        return $this->change($name, $expectedRevision, static fn(Experiment $experiment): Experiment => new Experiment(
            name: $experiment->name,
            variants: $experiment->variants,
            fallbackVariant: $experiment->fallbackVariant,
            enabled: $experiment->enabled,
            salt: $experiment->salt,
            targeting: $targeting,
        ));
    }

    /**
     * @param Closure(Experiment): Experiment $change
     */
    private function change(string $name, ?int $expectedRevision, Closure $change): ExperimentRecord
    {
        $current = $this->row->read($this->stored($name));

        if ($current instanceof InvalidExperimentRecord) {
            throw new InvalidExperimentException(sprintf(
                'Invalid row "%s" in the table of experiments: %s. A part of it cannot be changed: replace the '
                . 'whole definition with update() or ab-testing:update',
                $name,
                $current->reason,
            ));
        }

        return $this->update($change($current->experiment), $expectedRevision ?? $current->revision);
    }

    private function switch(string $name, ?int $expectedRevision, string|Expression $state): ExperimentRecord|InvalidExperimentRecord
    {
        $condition = ['name' => $name];

        if ($expectedRevision !== null) {
            $condition['revision'] = $expectedRevision;
        }

        $affected = $this->db->createCommand()->update(
            table: $this->table,
            columns: ['state' => $state, 'revision' => new Expression('[[revision]] + 1'), 'updated_at' => $this->now()],
            condition: $condition,
        )->execute();

        if ($affected !== 1) {
            throw $expectedRevision === null || $this->find($name) === null
                ? self::notFound($name)
                : self::conflict($name, $expectedRevision);
        }

        $this->changed();

        return $this->row->read($this->stored($name));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function rows(): array
    {
        /** @var list<array<array-key, mixed>> */
        return (new Query($this->db))->from($this->table)->orderBy('name')->all();
    }

    /**
     * @return array<array-key, mixed>|null
     */
    private function find(string $name): ?array
    {
        /** @var array<array-key, mixed>|null */
        return (new Query($this->db))->from($this->table)->where(['name' => $name])->one();
    }

    /**
     * @return array<array-key, mixed>
     */
    private function stored(string $name): array
    {
        return $this->find($name) ?? throw self::notFound($name);
    }

    private function exists(string $name): bool
    {
        try {
            return $this->find($name) !== null;
        } catch (Exception) {
            // the insert has failed for a reason of its own, and that one is reported
            return false;
        }
    }

    /**
     * The rows of the cache, or of the table when the cache cannot be trusted. A cache
     * that does not answer is not an error: the table is there.
     *
     * @return array<array-key, mixed>
     */
    private function currentRows(): array
    {
        if (!$this->cache instanceof CacheInterface) {
            return $this->rows();
        }

        try {
            $cached = iterator_to_array($this->cache->getMultiple([$this->cacheKey, $this->changingKey]));
        } catch (Exception) {
            return $this->rows();
        }

        if (isset($cached[$this->changingKey])) {
            // a change waits for its commit, or has just got it: what a reader would cache
            // now may be what was true before
            return $this->rows();
        }

        if (isset($cached[$this->cacheKey]) && \is_array($cached[$this->cacheKey])) {
            return $cached[$this->cacheKey];
        }

        $rows = $this->rows();

        if ($this->db->getTransaction() instanceof TransactionInterface) {
            // what this transaction sees may be older than the last change
            return $rows;
        }

        try {
            $this->cache->set($this->cacheKey, $rows, $this->cacheTtl);
        } catch (Exception) {
            // the next request reads the table again
        }

        return $rows;
    }

    /**
     * Drops the cached rows. Inside a transaction of the caller that is not enough: a
     * reader would fill the cache again before the commit, with what was true before the
     * change. So a marker tells every reader to read the table, for as long as cached rows
     * live.
     */
    private function changed(): void
    {
        try {
            if ($this->db->getTransaction() instanceof TransactionInterface) {
                $this->cache?->set($this->changingKey, true, $this->cacheTtl);
            }

            $this->cache?->delete($this->cacheKey);
        } catch (Exception) {
            // the change is saved, and what is cached expires on its own
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(ExperimentRow::DATE_FORMAT);
    }

    private static function notFound(string $name): ExperimentNotFoundException
    {
        return new ExperimentNotFoundException(sprintf('There is no experiment "%s"', $name));
    }

    private static function conflict(string $name, int $revision): RevisionConflictException
    {
        return new RevisionConflictException(sprintf('Experiment "%s" is not at revision %d', $name, $revision));
    }
}
