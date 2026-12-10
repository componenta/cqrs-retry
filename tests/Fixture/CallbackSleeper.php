<?php

declare(strict_types=1);

namespace Componenta\CQRS\Tests\Fixture;

use Closure;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Clock\SleeperInterface;
use Componenta\Retry\RetryExecutor;
use LogicException;

/** Controlled wait boundary for the real shared RetryExecutor. */
final readonly class CallbackSleeper implements SleeperInterface
{
    /** @param Closure(int): void $callback */
    private function __construct(private ManualMonotonicClock $clock, private Closure $callback) {}

    /** @param Closure(int): void $callback */
    public static function executor(Closure $callback): RetryExecutor
    {
        $clock = new ManualMonotonicClock();
        return new RetryExecutor(new self($clock, $callback), $clock);
    }

    public function sleepMicroseconds(int $microseconds): void
    {
        if ($microseconds % 1000 !== 0) {
            throw new LogicException('Expected an integral millisecond interval in this fixture.');
        }
        ($this->callback)(intdiv($microseconds, 1000));
        $this->clock->advance($microseconds * 1000);
    }
}
