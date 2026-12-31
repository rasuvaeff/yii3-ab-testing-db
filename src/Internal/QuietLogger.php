<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Internal;

use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A logger that cannot write must not break what it only reports: the other experiments are
 * valid, and the change is made.
 *
 * @internal
 */
final class QuietLogger extends AbstractLogger
{
    public function __construct(private readonly LoggerInterface $logger) {}

    #[\Override]
    public function log(mixed $level, string|\Stringable $message, array $context = []): void
    {
        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable) {
            // there is nobody else to tell
        }
    }
}
