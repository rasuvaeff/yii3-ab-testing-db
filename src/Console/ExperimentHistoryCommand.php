<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentChange;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @api
 */
#[AsCommand(name: 'ab-testing:history', description: 'Show who changed an experiment, when and to what')]
final class ExperimentHistoryCommand extends Command
{
    use CommandInput;

    public function __construct(private readonly DbExperimentRepository $experiments)
    {
        parent::__construct();
    }

    #[\Override]
    protected function configure(): void
    {
        $this
            ->addArgument('name', InputArgument::REQUIRED, 'Name of the experiment, a deleted one too')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'How many of the last changes', '50');
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = $this->argument($input, 'name');
        $changes = $this->experiments->history($name, self::number('Limit', $this->option($input, 'limit')));

        if ($changes === []) {
            $output->writeln(sprintf('No changes of "%s" are recorded', $name));

            return self::SUCCESS;
        }

        (new Table($output))
            ->setHeaders(['When, UTC', 'Who', 'What', 'Revision', 'State', 'Variants', 'Fallback', 'Salt', 'Targeting'])
            ->setRows(array_map(self::row(...), $changes))
            ->render();

        return self::SUCCESS;
    }

    /**
     * @return list<int|string>
     */
    private static function row(ExperimentChange $change): array
    {
        return [
            $change->changedAt->format('Y-m-d H:i:s'),
            // a text of anybody: a console tag in it is a text too
            OutputFormatter::escape($change->actor ?? ''),
            $change->action->value,
            $change->revision,
            $change->state,
            $change->definition['variants'] ?? '',
            $change->definition['fallback_variant'] ?? '',
            $change->definition['salt'] ?? '',
            OutputFormatter::escape($change->definition['targeting'] ?? 'everyone'),
        ];
    }
}
