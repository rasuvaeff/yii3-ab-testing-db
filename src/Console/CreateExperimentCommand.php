<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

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
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the experiment')
            ->addArgument('variants', InputArgument::REQUIRED, 'Weights as JSON: {"control":50,"green":50}')
            ->addArgument('fallback', InputArgument::REQUIRED, 'Variant for those who do not take part')
            ->addOption('targeting', null, InputOption::VALUE_REQUIRED, 'Rule as JSON: {"type":"attribute","attribute":"country","value":"DE"}')
            ->addOption('salt', null, InputOption::VALUE_REQUIRED, 'Salt of the draw, the name by default')
            ->addOption('run', null, InputOption::VALUE_NONE, 'Start at once instead of leaving a draft');
    }

    #[\Override]
    protected function change(InputInterface $input): ExperimentRecord
    {
        $targeting = $this->option($input, 'targeting');

        return $this->experiments->create(new Experiment(
            name: $this->argument($input, 'name'),
            variants: self::json($this->argument($input, 'variants'), 'Variants'),
            fallbackVariant: $this->argument($input, 'fallback'),
            enabled: $input->getOption('run') === true,
            salt: $this->option($input, 'salt'),
            targeting: $targeting === null ? null : $this->rules->parse(self::json($targeting, 'Targeting')),
        ));
    }
}
