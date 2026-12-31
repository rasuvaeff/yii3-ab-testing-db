<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\Yii3AbTestingDb\DbAssignmentStore;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Deletes an experiment and the kept variants of its participants, both or neither.
 *
 * @api
 */
#[AsCommand(name: 'ab-testing:delete', description: 'Delete an experiment that is not running, with the kept variants')]
final class DeleteExperimentCommand extends Command
{
    use CommandInput;

    public function __construct(
        private readonly DbExperimentRepository $experiments,
        private readonly DbAssignmentStore $assignments,
        private readonly ConnectionInterface $db,
    ) {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'Name of the experiment');
        $this->addRevisionArgument('Refuse if the experiment is not at this revision');
        $this->addActorOption();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $this->argument($input, 'name');
        $revision = $this->revision($input);
        $actor = $this->option($input, 'by');
        $answer = '';
        $this->db->transaction(function () use ($name, $revision, $actor, &$answer): void {
            $this->experiments->delete($name, $revision, $actor);
            $answer = sprintf(
                'Experiment "%s" is deleted, with the kept variants of %d subjects',
                $name,
                $this->assignments->deleteExperiment($name),
            );
        });
        // now it is committed
        $output->writeln($answer);

        return self::SUCCESS;
    }
}
