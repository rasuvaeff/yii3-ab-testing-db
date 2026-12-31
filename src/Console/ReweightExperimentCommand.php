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
#[AsCommand(name: 'ab-testing:reweight', description: 'Replace the weights of the variants')]
final class ReweightExperimentCommand extends ExperimentCommand
{
    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the experiment')
            ->addArgument('variants', InputArgument::REQUIRED, 'Weights as JSON: {"control":20,"green":80}');
        $this->addRevisionArgument('Refuse if the experiment is not at this revision; without it the revision is the one the command reads, and a change made by somebody else in that moment still refuses it');
    }

    #[\Override]
    protected function change(InputInterface $input): ExperimentRecord
    {
        return $this->experiments->reweight(
            name: $this->argument($input, 'name'),
            variants: self::json($this->argument($input, 'variants'), 'Variants'),
            expectedRevision: $this->revision($input),
            actor: $this->option($input, 'by'),
        );
    }
}
