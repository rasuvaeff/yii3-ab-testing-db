<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests;

use InvalidArgumentException;
use Rasuvaeff\Yii3AbTestingDb\AbAssignmentsTableName;
use Rasuvaeff\Yii3AbTestingDb\AbExperimentsTableName;
use Testo\Assert;
use Testo\Codecov\Covers;
use Testo\Data\DataProvider;
use Testo\Expect;
use Testo\Test;

#[Test]
#[Covers(AbAssignmentsTableName::class)]
#[Covers(AbExperimentsTableName::class)]
final class TableNameTest
{
    #[DataProvider('validProvider')]
    public function acceptsAName(string $name): void
    {
        Assert::same((new AbExperimentsTableName($name))->value, $name);
        Assert::same((new AbAssignmentsTableName($name))->value, $name);
    }

    public static function validProvider(): iterable
    {
        yield 'plain' => ['shop_experiments'];
        yield 'with a schema' => ['shop.Experiments_2'];
        yield 'one character' => ['_'];
    }

    public function hasADefault(): void
    {
        Assert::same((new AbExperimentsTableName())->value, 'ab_experiments');
        Assert::same((new AbAssignmentsTableName())->value, 'ab_assignments');
    }

    #[DataProvider('invalidProvider')]
    public function refusesAnythingElseForExperiments(string $name): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage(sprintf('Invalid table name "%s"', $name));

        new AbExperimentsTableName($name);
    }

    #[DataProvider('invalidProvider')]
    public function refusesAnythingElseForAssignments(string $name): void
    {
        Expect::exception(InvalidArgumentException::class)->withMessage(sprintf('Invalid table name "%s"', $name));

        new AbAssignmentsTableName($name);
    }

    public static function invalidProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'digit first' => ['1experiments'];
        yield 'SQL' => ['ab; DROP TABLE users'];
        yield 'quote' => ['ab`'];
        yield 'line break' => ["ab\n"];
        yield 'three parts' => ['a.b.c'];
        yield 'text before' => [' ab'];
    }
}
