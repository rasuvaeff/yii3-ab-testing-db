<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Console;

use InvalidArgumentException;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;

/**
 * Reads what a command was given.
 *
 * @internal
 */
trait CommandInput
{
    final protected function addRevisionArgument(string $description): void
    {
        $this->addArgument('revision', InputArgument::OPTIONAL, $description);
    }

    final protected function addActorOption(): void
    {
        $this->addOption('by', null, InputOption::VALUE_REQUIRED, 'Who makes the change, for ab-testing:history');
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
     * @return positive-int
     */
    private static function number(string $what, ?string $text): int
    {
        $number = filter_var($text, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99_999]]);

        return $number === false
            ? throw new InvalidArgumentException(sprintf('%s must be a number from 1 to 99999, got "%s"', $what, $text ?? ''))
            : $number;
    }

    private static function text(mixed $value): ?string
    {
        return \is_scalar($value) ? (string) $value : null;
    }
}
