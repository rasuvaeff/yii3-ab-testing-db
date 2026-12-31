<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputInterface;

/**
 * @api
 */
#[AsCommand(name: 'ab-testing:create', description: 'Create an experiment')]
final class CreateExperimentCommand extends ExperimentCommand
{
    public function __construct(DbExperimentRepository $experiments, private readonly RuleParser $rules)
    {
        parent::__construct($experiments);
    }

    #[\Override]
    protected function configure(): void
    {
        $this->addDefinition(run: 'Start at once instead of leaving a draft');
    }

    #[\Override]
    protected function change(InputInterface $input): ExperimentRecord
    {
        return $this->experiments->create($this->definition($input, $this->rules), $this->option($input, 'by'));
    }
}
