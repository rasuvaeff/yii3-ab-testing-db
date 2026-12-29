<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use Rasuvaeff\AbTesting\Targeting\TargetingRule;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\ExperimentRecord;
use Rasuvaeff\Yii3AbTestingDb\Internal\ExperimentRow;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Fails when a row is not a valid experiment, so it also checks a table edited by hand.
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
        (new Table($output))
            ->setHeaders(['Name', 'State', 'Revision', 'Variants', 'Fallback', 'Targeting'])
            ->setRows(array_map(static fn(ExperimentRecord $record): array => [
                $record->experiment->name,
                $record->state->value,
                $record->revision,
                self::json($record->experiment->variants),
                $record->experiment->fallbackVariant,
                $record->experiment->targeting instanceof TargetingRule ? self::json($record->experiment->targeting->toArray()) : 'everyone',
            ], $this->experiments->list()))
            ->render();

        return self::SUCCESS;
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private static function json(array $value): string
    {
        return json_encode($value, ExperimentRow::JSON_FLAGS);
    }
}
