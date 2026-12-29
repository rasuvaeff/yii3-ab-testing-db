<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use InvalidArgumentException;
use Rasuvaeff\AbTesting\Exception\InvalidExperimentException;
use Rasuvaeff\AbTesting\Targeting\RuleParser;
use Rasuvaeff\Yii3AbTestingDb\Console\CreateExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\DisableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\EnableExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ListExperimentsCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\ReweightExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\Console\TargetExperimentCommand;
use Rasuvaeff\Yii3AbTestingDb\DbExperimentRepository;
use Rasuvaeff\Yii3AbTestingDb\Exception\RevisionConflictException;
use Rasuvaeff\Yii3AbTestingDb\Tests\Support\Database;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Lifecycle\BeforeTest;
use Testo\Test;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * The commands as an operator types them.
 */
#[Test]
#[Covers(CreateExperimentCommand::class)]
#[Covers(DisableExperimentCommand::class)]
#[Covers(EnableExperimentCommand::class)]
#[Covers(ExperimentCommand::class)]
#[Covers(ListExperimentsCommand::class)]
#[Covers(ReweightExperimentCommand::class)]
#[Covers(TargetExperimentCommand::class)]
final class ConsoleCommandsTest
{
    private ConnectionInterface $db;

    private DbExperimentRepository $repository;

    private Application $console;

    #[BeforeTest]
    public function setUp(): void
    {
        $this->db = Database::migrated();
        $this->repository = new DbExperimentRepository($this->db);
        $this->console = new Application();
        $this->console->setAutoExit(boolean: false);
        $this->console->setCatchExceptions(boolean: false);

        // the names come from the params of the package
        $commands = (require __DIR__ . '/../config/params.php')['yiisoft/yii-console']['commands'];

        foreach ($commands as $name => $class) {
            $command = \in_array($class, [CreateExperimentCommand::class, TargetExperimentCommand::class], strict: true)
                ? new $class($this->repository, new RuleParser())
                : new $class($this->repository);
            Assert::same($command->getName(), $name);
            Assert::notSame($command->getDescription(), '');
            $this->console->addCommands([$command]);
        }
    }

    public function anExperimentFromTheDraftToTheEnd(): void
    {
        Assert::same(
            $this->run('ab-testing:create checkout \'{"control":50,"green":50}\' control'),
            "Experiment \"checkout\" is draft, revision 1\n",
        );
        Assert::same($this->run('ab-testing:enable checkout'), "Experiment \"checkout\" is running, revision 2\n");
        Assert::same(
            $this->run('ab-testing:reweight checkout \'{"control":20,"green":80}\' 2'),
            "Experiment \"checkout\" is running, revision 3\n",
        );
        Assert::same(
            $this->run('ab-testing:target checkout \'{"type":"attribute","attribute":"country","value":"DE"}\' 3'),
            "Experiment \"checkout\" is running, revision 4\n",
        );
        Assert::same($this->run('ab-testing:list'), <<<'TEXT'
            +----------+---------+----------+---------------------------+----------+---------------------------------------------------------+
            | Name     | State   | Revision | Variants                  | Fallback | Targeting                                               |
            +----------+---------+----------+---------------------------+----------+---------------------------------------------------------+
            | checkout | running | 4        | {"control":20,"green":80} | control  | {"type":"attribute","attribute":"country","value":"DE"} |
            +----------+---------+----------+---------------------------+----------+---------------------------------------------------------+

            TEXT);
        Assert::same($this->run('ab-testing:target checkout everyone'), "Experiment \"checkout\" is running, revision 5\n");
        Assert::null($this->repository->get('checkout')->experiment->targeting);
        Assert::same($this->run('ab-testing:disable checkout 5'), "Experiment \"checkout\" is stopped, revision 6\n");
        Assert::string($this->run('ab-testing:list'))->contains('| everyone  |');
    }

    public function createsARunningExperimentWithEverything(): void
    {
        Assert::same(
            $this->run('ab-testing:create checkout \'{"control":1,"green":3}\' green --run --salt=round-2 --targeting=\'{"type":"in","attribute":"country","values":["DE","AT"]}\''),
            "Experiment \"checkout\" is running, revision 1\n",
        );
        $experiment = $this->repository->get('checkout')->experiment;

        Assert::same($experiment->variants, ['control' => 1, 'green' => 3]);
        Assert::same($experiment->fallbackVariant, 'green');
        Assert::same($experiment->salt, 'round-2');
        Assert::same($experiment->targeting?->toArray()['type'], 'in');
    }

    /**
     * @param class-string<\Throwable> $exception
     */
    #[DataProvider('refusedProvider')]
    public function aWrongCommandIsAnErrorAndChangesNothing(string $command, string $exception, string $message): void
    {
        $this->run('ab-testing:create search \'{"control":1}\' control');
        $refused = null;

        try {
            $this->run($command);
        } catch (\Throwable $failure) {
            $refused = $failure;
        }

        Assert::instanceOf($refused, $exception);
        Assert::string($refused->getMessage())->contains($message);
        Assert::same($this->repository->get('search')->revision, 1);
        Assert::count($this->repository->list(), 1);
    }

    public static function refusedProvider(): iterable
    {
        yield 'variants are not JSON' => ['ab-testing:create checkout control:50 control', InvalidArgumentException::class, 'Variants must be a JSON object, got: control:50'];
        yield 'weights are not JSON' => ['ab-testing:reweight search 50', InvalidArgumentException::class, 'Variants must be a JSON object, got: 50'];
        yield 'targeting is not JSON' => ['ab-testing:target search DE', InvalidArgumentException::class, 'Targeting must be a JSON object, got: DE'];
        yield 'empty targeting' => ['ab-testing:create checkout \'{"control":1}\' control --targeting=', InvalidArgumentException::class, 'Targeting must be a JSON object, got: '];
        yield 'unknown fallback' => ['ab-testing:create checkout \'{"control":1}\' green', InvalidExperimentException::class, 'Fallback variant "green" does not exist'];
        yield 'revision is a word' => ['ab-testing:disable search last', InvalidArgumentException::class, 'Revision must be a number, got "last"'];
        yield 'revision is zero' => ['ab-testing:enable search 0', InvalidArgumentException::class, 'Revision must be a number, got "0"'];
        yield 'revision has a tail' => ['ab-testing:enable search 1x', InvalidArgumentException::class, 'Revision must be a number, got "1x"'];
        yield 'revision has a head' => ['ab-testing:enable search x1', InvalidArgumentException::class, 'Revision must be a number, got "x1"'];
        yield 'old revision' => ['ab-testing:enable search 7', RevisionConflictException::class, 'Experiment "search" is not at revision 7'];
    }

    /**
     * Another command calls this one: a revision that is a number is still a revision.
     */
    public function aRevisionGivenAsANumberIsNotIgnored(): void
    {
        $this->run('ab-testing:create checkout \'{"control":1}\' control');
        Expect::exception(RevisionConflictException::class);

        $this->console->run(new ArrayInput(['ab-testing:disable', 'name' => 'checkout', 'revision' => 7]), new BufferedOutput());
    }

    public function theListFindsABrokenRow(): void
    {
        $this->run('ab-testing:create checkout \'{"control":1}\' control');
        $this->db->createCommand()->update('ab_experiments', ['variants' => 'control'])->execute();
        Expect::exception(InvalidExperimentException::class);

        $this->run('ab-testing:list');
    }

    private function run(string $command): string
    {
        $output = new BufferedOutput();
        Assert::same($this->console->run(new StringInput($command), $output), 0);

        return $output->fetch();
    }
}
