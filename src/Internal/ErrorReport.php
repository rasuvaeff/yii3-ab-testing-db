<?php

declare(strict_types=1);

namespace Rasuvaeff\Yii3AbTestingDb\Internal;

use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Errors for the logger of the application. One that cannot write must not break what it only
 * reports: the other experiments are valid, and the change is made.
 *
 * @internal
 */
final readonly class ErrorReport
{
    public function __construct(private LoggerInterface $logger) {}

    /**
     * @param array<string, mixed> $context
     */
    public function error(string $message, array $context): void
    {
        try {
            $this->logger->error($message, $context);
        } catch (Throwable) {
            // there is nobody else to tell
        }
    }
}
