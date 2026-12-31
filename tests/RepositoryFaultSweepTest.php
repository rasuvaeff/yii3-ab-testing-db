<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerAwareInterface;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\PropertyTesting\Sim\FaultMode;
use Rasuvaeff\PropertyTesting\Sim\Faults;
use Rasuvaeff\PropertyTesting\Sim\FaultSweep;
use Rasuvaeff\PropertyTesting\Sim\SimulationViolation;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Rasuvaeff\Yii3AbTestingDb\Internal\ChangeLog;
use Rasuvaeff\Yii3AbTestingDb\Internal\ErrorReport;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\FaultyCache;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Test;

/**
 * Stops an experiment while every statement, every cache call and every line of the log
 * fails in turn, alone and in pairs.
 */
#[Test]
#[Covers(DbExperimentRepository::class)]
#[Covers(ChangeLog::class)]
#[Covers(ErrorReport::class)]
final class RepositoryFaultSweepTest
{
    public function aStoppedExperimentIsInTheHistoryOrInTheLog(): void
    {
        $report = (new FaultSweep(
            failures: ['down' => static fn(string $operation, FaultMode $mode): \Throwable => new \RuntimeException($operation)],
            depth: 2,
        ))->run(static function (Faults $faults): void {
            $db = Database::migrated();
            $plain = new DbExperimentRepository($db);
            $plain->create(new Experiment('checkout', ['control' => 50, 'green' => 50], 'control'));

            $cache = new FaultyCache($faults);
            $log = self::log($faults, 'log');
            $repository = new DbExperimentRepository($db, cache: $cache, logger: $log);
            $statements = self::log($faults, null);
            if ($db instanceof LoggerAwareInterface) {
                $db->setLogger($statements);
            }

            $failed = false;

            try {
                $repository->disable('checkout');
            } catch (\Throwable) {
                $failed = true;
            }

            $faults->disarm();
            $stopped = $plain->get('checkout')->state === ExperimentState::Stopped;
            $known = \count($plain->history('checkout')) === 2 || $log->lines > 0 || \in_array('log', $faults->fired(), strict: true);
            $database = array_filter($faults->fired(), static fn(string $operation): bool => \in_array($operation, ['UPDATE', 'SELECT'], strict: true));

            self::check(!$stopped || $known, 'nobody knows about the change');
            self::check($failed === ($database !== []), 'the cache, the history or the log decided the outcome');
        });

        Assert::same($report->operations, ['UPDATE', 'cache.delete', 'SELECT', 'INSERT', 'log']);
    }

    /**
     * Fails as one operation, or as the first word of each message: the connection tells its
     * logger every statement before it runs.
     */
    private static function log(Faults $faults, ?string $operation): AbstractLogger
    {
        return new class ($faults, $operation) extends AbstractLogger {
            public int $lines = 0;

            public function __construct(private readonly Faults $faults, private readonly ?string $operation) {}

            #[\Override]
            public function log(mixed $level, string|\Stringable $message, array $context = []): void
            {
                $operation = $this->operation ?? strtok((string) $message, ' ');

                if ($this->operation === null && !\in_array($operation, ['UPDATE', 'SELECT', 'INSERT'], strict: true)) {
                    return;
                }

                $this->faults->around((string) $operation, function (): void {
                    ++$this->lines;
                });
            }
        };
    }

    private static function check(bool $holds, string $violation): void
    {
        if (!$holds) {
            throw new SimulationViolation($violation);
        }
    }
}
