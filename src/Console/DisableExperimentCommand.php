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
#[AsCommand(name: 'ab-testing:disable', description: 'Stop an experiment: everyone sees the fallback variant')]
final class DisableExperimentCommand extends ExperimentCommand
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
        return $this->experiments->disable($this->argument($input, 'name'), $this->revision($input));
    }
}
