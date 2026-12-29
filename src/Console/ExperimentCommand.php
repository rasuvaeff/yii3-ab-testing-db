<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use InvalidArgumentException;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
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

    abstract protected function change(InputInterface $input): ExperimentRecord;

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $record = $this->change($input);
        $output->writeln(sprintf(
            'Experiment "%s" is %s, revision %d',
            $record->experiment->name,
            $record->state->value,
            $record->revision,
        ));

        return self::SUCCESS;
    }

    final protected function addRevisionArgument(): void
    {
        $this->addArgument(
            'revision',
            InputArgument::OPTIONAL,
            'Refuse if the experiment is not at this revision; without it the change applies to whatever is there',
        );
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
