<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\AbTesting\Targeting\TargetingRule;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\Internal\ExperimentRow;
use Rasuvaeff\Yii3AbTestingDb\InvalidExperimentRecord;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Helper\TableCell;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Shows every row, and a row that is not a valid experiment with the reason. Exits with
 * an error when there is such a row, so it also checks a table edited by hand.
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

        return array_filter($records, static fn(object $record): bool => $record instanceof InvalidExperimentRecord) === []
            ? self::SUCCESS
            : self::FAILURE;
    }

    /**
     * @return list<int|string|TableCell>
     */
    private static function row(ExperimentRecord|InvalidExperimentRecord $record): array
    {
        if ($record instanceof InvalidExperimentRecord) {
            return [
                $record->name,
                sprintf('not valid (%s)', $record->state),
                $record->revision,
                new TableCell($record->reason, ['colspan' => 4]),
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
