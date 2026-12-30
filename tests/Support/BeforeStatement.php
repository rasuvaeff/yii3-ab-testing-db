<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Tests\Support;

use Closure;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerAwareInterface;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Stands for another request that gets in between two statements of the code under test:
 * runs once, right before the first statement that starts with the given word.
 */
final class BeforeStatement extends AbstractLogger
{
    private bool $done = false;

    /**
     * @param Closure(): void $do
     */
    private function __construct(private readonly string $word, private readonly Closure $do) {}

    /**
     * @param Closure(): void $do
     */
    public static function of(ConnectionInterface $db, string $word, Closure $do): void
    {
        $db instanceof LoggerAwareInterface
            ? $db->setLogger(new self($word, $do))
            : throw new RuntimeException('The connection tells nobody about its statements');
    }

    #[\Override]
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        if (!$this->done && str_starts_with((string) $message, $this->word)) {
            $this->done = true;
            ($this->do)();
        }
    }
}
