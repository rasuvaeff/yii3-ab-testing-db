<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;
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
        $this->addRevisionArgument('Refuse if the experiment is not at this revision; without it the switch is never refused');
    }

    #[\Override]
    protected function change(InputInterface $input): ExperimentRecord|InvalidExperimentRecord
    {
        return $this->experiments->disable($this->argument($input, 'name'), $this->revision($input), $this->option($input, 'by'));
    }
}
