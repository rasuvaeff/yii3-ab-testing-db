<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use DateInterval;
use Psr\Clock\ClockInterface;
use Rasuvaeff\AbTesting\SystemClock;
use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Deletes the kept variants of experiments that were stopped long ago; the experiments
 * stay. Kept variants of a name that is not in the table are not touched: that experiment
 * may be defined elsewhere.
 *
 * @api
 */
#[AsCommand(name: 'ab-testing:cleanup', description: 'Delete the kept variants of experiments stopped long ago')]
final class CleanupAssignmentsCommand extends Command
{
    use CommandInput;

    private readonly ClockInterface $clock;

    public function __construct(
        private readonly DbExperimentRepository $experiments,
        private readonly DbAssignmentStore $assignments,
        ?ClockInterface $clock = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('days', InputArgument::REQUIRED, 'Days since the last change of a stopped experiment');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $days = self::number('Days', $this->argument($input, 'days'));
        $before = $this->clock->now()->sub(new DateInterval('P' . $days . 'D'));

        foreach ($this->experiments->list() as $record) {
            if (!$record instanceof ExperimentRecord || $record->state !== ExperimentState::Stopped || $record->updatedAt > $before) {
                continue;
            }

            $name = $record->experiment->name;
            $output->writeln(sprintf('Experiment "%s": %d subjects', $name, $this->assignments->deleteExperiment($name)));
        }

        return self::SUCCESS;
    }
}
