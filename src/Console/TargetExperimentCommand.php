<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

/**
 * @api
 */
#[AsCommand(name: 'ab-testing:target', description: 'Change who takes part in an experiment')]
final class TargetExperimentCommand extends ExperimentCommand
{
    public function __construct(DbExperimentRepository $experiments, private readonly RuleParser $rules)
    {
        parent::__construct($experiments);
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the experiment')
            ->addArgument('targeting', InputArgument::REQUIRED, 'Rule as JSON, or "everyone"');
        $this->addRevisionArgument('Refuse if the experiment is not at this revision; without it the revision is the one the command reads, and a change made by somebody else in that moment still refuses it');
    }

    #[\Override]
    protected function change(InputInterface $input): ExperimentRecord
    {
        $targeting = $this->argument($input, 'targeting');

        return $this->experiments->target(
            name: $this->argument($input, 'name'),
            targeting: $targeting === 'everyone' ? null : $this->rules->parse(self::json($targeting, 'Targeting')),
            expectedRevision: $this->revision($input),
            actor: $this->option($input, 'by'),
        );
    }
}
