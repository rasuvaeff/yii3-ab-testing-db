<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb;

use Closure;
use DateTimeZone;
use Exception;
use Psr\Clock\ClockInterface;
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
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;
use Yiisoft\Db\Query\Query;

/**
 * Experiments in a table: the application reads them through
 * {@see ExperimentProvider}, and an operator changes them while it runs.
 *
 * With a cache a change made here is seen at once. Another process, or a reader that
 * was in the middle of filling the cache, may go on with the previous definition for
 * `$cacheTtl` seconds.
 *
 * @api
 */
final readonly class DbExperimentRepository implements ExperimentProvider
{
    private string $table;

    private ExperimentRow $row;

    private string $cacheKey;

    private ClockInterface $clock;

    /**
     * @param ?RuleParser $rules needed when targeting uses rules of the application
     * @param ?string $cacheKey null derives it from the name of the table; give one when two
     *     databases with the same table share the cache
     */
    public function __construct(
        private ConnectionInterface $db,
        ?AbExperimentsTableName $table = null,
        ?RuleParser $rules = null,
        private ?CacheInterface $cache = null,
        private int $cacheTtl = 60,
        ?string $cacheKey = null,
        ?ClockInterface $clock = null,
    ) {
        $this->table = ($table ?? new AbExperimentsTableName())->value;
        $this->row = new ExperimentRow($rules ?? new RuleParser());
        // rows are cached and not objects, so an update of the library finds nothing it cannot read
        $this->cacheKey = $cacheKey ?? 'ab-testing.experiments.' . substr(hash('sha256', $this->table), 0, 16);
        $this->clock = $clock ?? new SystemClock();
    }

    /**
     * @return list<Experiment>
     *
     * @throws InvalidExperimentException when a row was edited by hand and is not valid
     */
    #[\Override]
    public function getExperiments(): array
    {
        $rows = $this->cachedRows();

        if ($rows === null) {
            $rows = $this->rows();
            $this->remember($rows);
        }

        return array_map(fn(array $row): Experiment => $this->row->decode($row)->experiment, $rows);
    }

    /**
     * @return list<ExperimentRecord> by name, never from the cache
     *
     * @throws InvalidExperimentException
     */
    public function list(): array
    {
        return array_map($this->row->decode(...), $this->rows());
    }

    /**
     * @throws ExperimentNotFoundException
     */
    public function get(string $name): ExperimentRecord
    {
        /** @var array<array-key, mixed>|null $row */
        $row = (new Query($this->db))->from($this->table)->where(['name' => $name])->one();

        return $row === null
            ? throw new ExperimentNotFoundException(sprintf('There is no experiment "%s"', $name))
            : $this->row->decode($row);
    }

    /**
     * An enabled experiment starts at once, a disabled one is a draft.
     *
     * @throws ExperimentAlreadyExistsException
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
                ...$this->row->encode($experiment, $state),
                'revision' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ])->execute());
        } catch (IntegrityException $failure) {
            throw new ExperimentAlreadyExistsException(
                message: sprintf('Experiment "%s" already exists', $experiment->name),
                previous: $failure,
            );
        }

        $this->forgetCached();

        return $this->get($experiment->name);
    }

    /**
     * Replaces the definition, the switch included.
     *
     * @throws ExperimentNotFoundException
     * @throws RevisionConflictException when the experiment is not at this revision any more
     */
    public function update(Experiment $experiment, int $expectedRevision): ExperimentRecord
    {
        $current = $this->get($experiment->name);
        $state = match (true) {
            $experiment->enabled => ExperimentState::Running,
            $current->state === ExperimentState::Running => ExperimentState::Stopped,
            default => $current->state,
        };
        $affected = $this->db->createCommand()->update(
            table: $this->table,
            columns: [
                ...$this->row->encode($experiment, $state),
                'revision' => $expectedRevision + 1,
                'updated_at' => $this->now(),
            ],
            condition: ['name' => $experiment->name, 'revision' => $expectedRevision],
        )->execute();

        if ($affected !== 1) {
            throw new RevisionConflictException(
                sprintf('Experiment "%s" is not at revision %d', $experiment->name, $expectedRevision),
            );
        }

        $this->forgetCached();

        return $this->get($experiment->name);
    }

    /**
     * @param ?int $expectedRevision null: whatever it is now
     *
     * @throws ExperimentNotFoundException
     * @throws RevisionConflictException
     */
    public function enable(string $name, ?int $expectedRevision = null): ExperimentRecord
    {
        return $this->change($name, $expectedRevision, static fn(Experiment $experiment): Experiment => new Experiment(
            name: $experiment->name,
            variants: $experiment->variants,
            fallbackVariant: $experiment->fallbackVariant,
            enabled: true,
            salt: $experiment->salt,
            targeting: $experiment->targeting,
        ));
    }

    /**
     * Everyone sees the fallback variant, and the report does not count them.
     *
     * @throws ExperimentNotFoundException
     * @throws RevisionConflictException
     */
    public function disable(string $name, ?int $expectedRevision = null): ExperimentRecord
    {
        return $this->change($name, $expectedRevision, static fn(Experiment $experiment): Experiment => new Experiment(
            name: $experiment->name,
            variants: $experiment->variants,
            fallbackVariant: $experiment->fallbackVariant,
            enabled: false,
            salt: $experiment->salt,
            targeting: $experiment->targeting,
        ));
    }

    /**
     * @param array<array-key, mixed> $variants name => weight
     *
     * @throws ExperimentNotFoundException
     * @throws InvalidExperimentException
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
     *
     * @throws ExperimentNotFoundException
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
        $current = $this->get($name);

        return $this->update($change($current->experiment), $expectedRevision ?? $current->revision);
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
     * A cache that does not answer is not an error: the table is there.
     *
     * @return list<array<array-key, mixed>>|null
     */
    private function cachedRows(): ?array
    {
        try {
            /** @var list<array<array-key, mixed>>|null */
            return $this->cache?->get($this->cacheKey);
        } catch (Exception) {
            return null;
        }
    }

    /**
     * @param list<array<array-key, mixed>> $rows
     */
    private function remember(array $rows): void
    {
        try {
            $this->cache?->set($this->cacheKey, $rows, $this->cacheTtl);
        } catch (Exception) {
            // the next request reads the table again
        }
    }

    private function forgetCached(): void
    {
        try {
            $this->cache?->delete($this->cacheKey);
        } catch (Exception) {
            // the change is saved, and the cached rows expire on their own
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format(ExperimentRow::DATE_FORMAT);
    }
}
