<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use InvalidArgumentException;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;

/**
 * Writes a whole definition over the row, as `ab-testing:create` would have made it: what
 * is left out takes its default, not the value the row has. It does not read the row, so
 * it repairs one that is not a valid experiment.
 *
 * @api
 */
#[AsCommand(name: 'ab-testing:update', description: 'Replace the whole definition of an experiment, or repair its row')]
final class UpdateExperimentCommand extends ExperimentCommand
{
    public function __construct(DbExperimentRepository $experiments, private readonly RuleParser $rules)
    {
        parent::__construct($experiments);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addDefinition(run: 'Leave the experiment running, or start it; without the option it is stopped');
        $this->addArgument('revision', InputArgument::REQUIRED, 'Refuse if the experiment is not at this revision; ab-testing:list shows it');
    }

    #[\Override]
    protected function change(InputInterface $input): ExperimentRecord
    {
        return $this->experiments->update(
            experiment: $this->definition($input, $this->rules),
            expectedRevision: $this->revision($input) ?? throw new InvalidArgumentException('Revision must be a number, got nothing'),
            actor: $this->option($input, 'by'),
        );
    }
}
