<?php

declare(strict_types=1);

namespace Componenta\CQRS\Tests\Fixture;

use Closure;
use Componenta\Retry\SleeperInterface;

/** Controlled wait boundary for the real shared RetryExecutor. */
final readonly class CallbackSleeper implements SleeperInterface
{
    /** @param Closure(int): void $callback */
    public function __construct(private Closure $callback) {}

    public function sleep(int $milliseconds): void
    {
        ($this->callback)($milliseconds);
    }
}
