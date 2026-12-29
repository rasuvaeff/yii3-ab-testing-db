<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

/**
 * @api
 */
#[AsCommand(name: 'ab-testing:enable', description: 'Start an experiment')]
final class EnableExperimentCommand extends ExperimentCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::REQUIRED, 'Name of the experiment');
        $this->addRevisionArgument();
    }

    #[\Override]
    protected function change(InputInterface $input): ExperimentRecord
    {
        return $this->experiments->enable($this->argument($input, 'name'), $this->revision($input));
    }
}
