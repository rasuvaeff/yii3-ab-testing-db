<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use InvalidArgumentException;
use Rasuvaeff\AbTesting\Experiment;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\ExperimentState;
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * A command that changes one experiment and tells what it is now. A failure is an
 * exception: the console prints it and exits with an error.
 *
 * @internal
 */
abstract class ExperimentCommand extends Command
{
    public function __construct(protected readonly DbExperimentRepository $experiments)
    {
        parent::__construct();
    }

    abstract protected function change(InputInterface $input): ExperimentRecord|InvalidExperimentRecord;

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $record = $this->change($input);

        if ($record instanceof InvalidExperimentRecord) {
            // the switch works on a row that cannot be read, and the operator has to know about the row
            $output->writeln(sprintf(
                'Experiment "%s" is %s, revision %d, but its row is not a valid experiment and the application '
                . 'does not get it: %s. Replace it with ab-testing:update',
                $record->name,
                $record->state,
                $record->revision,
                $record->reason,
            ));

            // stopped is what was asked for; started, it still reaches nobody
            return $record->state === ExperimentState::Running->value ? self::FAILURE : self::SUCCESS;
        }

        $output->writeln(sprintf(
            'Experiment "%s" is %s, revision %d',
            $record->experiment->name,
            $record->state->value,
            $record->revision,
        ));

        return self::SUCCESS;
    }

    /**
     * The arguments and options of a whole definition, for the commands that write one.
     *
     * @param string $run what `--run` means for the command
     */
    final protected function addDefinition(string $run): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the experiment')
            ->addArgument('variants', InputArgument::REQUIRED, 'Weights as JSON: {"control":50,"green":50}')
            ->addArgument('fallback', InputArgument::REQUIRED, 'Variant for those who do not take part')
            ->addOption('targeting', null, InputOption::VALUE_REQUIRED, 'Rule as JSON: {"type":"attribute","attribute":"country","value":"DE"}; everyone takes part by default')
            ->addOption('salt', null, InputOption::VALUE_REQUIRED, 'Salt of the draw, the name by default; another salt draws every subject again')
            ->addOption('run', null, InputOption::VALUE_NONE, $run);
    }

    final protected function definition(InputInterface $input, RuleParser $rules): Experiment
    {
        $targeting = $this->option($input, 'targeting');

        return new Experiment(
            name: $this->argument($input, 'name'),
            variants: self::json($this->argument($input, 'variants'), 'Variants'),
            fallbackVariant: $this->argument($input, 'fallback'),
            // another command or a scheduler passes 1 or '1' for the flag
            enabled: (bool) $input->getOptions()['run'],
            salt: $this->option($input, 'salt'),
            targeting: $targeting === null ? null : $rules->parse(self::json($targeting, 'Targeting')),
        );
    }

    final protected function addRevisionArgument(string $description): void
    {
        $this->addArgument('revision', InputArgument::OPTIONAL, $description);
    }

    final protected function revision(InputInterface $input): ?int
    {
        $revision = self::text($input->getArguments()['revision'] ?? null);

        return match (true) {
            $revision === null => null,
            preg_match('/^[1-9]\d{0,17}\z/', $revision) === 1 => (int) $revision,
            default => throw new InvalidArgumentException(sprintf('Revision must be a number, got "%s"', $revision)),
        };
    }

    final protected function argument(InputInterface $input, string $name): string
    {
        return self::text($input->getArguments()[$name] ?? null) ?? '';
    }

    final protected function option(InputInterface $input, string $name): ?string
    {
        return self::text($input->getOptions()[$name] ?? null);
    }

    /**
     * @return array<array-key, mixed>
     */
    final protected static function json(string $json, string $what): array
    {
        /** @var mixed $value */
        $value = json_decode($json, associative: true);

        return \is_array($value)
            ? $value
            : throw new InvalidArgumentException(sprintf('%s must be a JSON object, got: %s', $what, $json));
    }

    private static function text(mixed $value): ?string
    {
        return \is_scalar($value) ? (string) $value : null;
    }
}
