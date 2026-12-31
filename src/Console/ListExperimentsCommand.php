<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\AbTesting\Targeting\TargetingRule;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\Internal\ExperimentRow;
use Rasuvaeff\Yii3AbTestingDb\Internal\ShareOverlaps;
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows every row, and a row that is not a valid experiment with the reason. Exits with
 * an error when there is such a row, so it also checks a table edited by hand. Warns when
 * running experiments with one salt of a `share` rule let the same subjects in.
 *
 * @api
 */
#[AsCommand(name: 'ab-testing:list', description: 'Show the experiments and check that they are valid')]
final class ListExperimentsCommand extends Command
{
    public function __construct(private readonly DbExperimentRepository $experiments)
    {
        parent::__construct();
    }

    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $records = $this->experiments->list();

        (new Table($output))
            ->setHeaders(['Name', 'State', 'Revision', 'Variants', 'Fallback', 'Salt', 'Targeting'])
            ->setRows(array_map(self::row(...), $records))
            ->render();
        $code = self::SUCCESS;

        foreach ($records as $record) {
            if ($record instanceof InvalidExperimentRecord) {
                $output->writeln(sprintf('Row "%s" is not a valid experiment: %s', $record->name, $record->reason));
                $code = self::FAILURE;
            }
        }

        foreach (ShareOverlaps::find($records) as $overlap) {
            // two tests may share visitors on purpose, so it is not an error
            $output->writeln(sprintf(
                'Experiments "%s" and "%s" both take slots %d to %d of the salt "%s": they do not exclude each other',
                $overlap['first'],
                $overlap['second'],
                $overlap['from'],
                $overlap['to'],
                $overlap['salt'],
            ));
        }

        return $code;
    }

    /**
     * @return list<int|string>
     */
    private static function row(ExperimentRecord|InvalidExperimentRecord $record): array
    {
        if ($record instanceof InvalidExperimentRecord) {
            return [
                $record->name,
                sprintf('not valid (%s)', $record->state),
                $record->revision,
                // as they are stored: ab-testing:update takes them all, and what is left out is lost
                $record->definition['variants'] ?? '',
                $record->definition['fallback_variant'] ?? '',
                $record->definition['salt'] ?? '',
                $record->definition['targeting'] ?? 'everyone',
            ];
        }

        $experiment = $record->experiment;

        return [
            $experiment->name,
            $record->state->value,
            $record->revision,
            ExperimentRow::json($experiment->variants),
            $experiment->fallbackVariant,
            $experiment->salt,
            $experiment->targeting instanceof TargetingRule ? ExperimentRow::json($experiment->targeting->toArray()) : 'everyone',
        ];
    }
}
