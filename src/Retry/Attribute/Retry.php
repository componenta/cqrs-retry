<?php

declare(strict_types=1);

namespace Componenta\CQRS\Retry\Attribute;

use Attribute;
use Closure;
use Componenta\Backoff\BackoffInterface;
use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\CQRS\Command\OperationInterface;
use InvalidArgumentException;
use Throwable;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Retry
{
    public BackoffInterface $backoff;

    /** @param null|(Closure(Throwable, OperationInterface, int): bool) $when */
    public function __construct(
        public int $maxAttempts = 3,
        ?BackoffInterface $backoff = null,
        public ?Closure $when = null,
        public ?int $maxElapsedMilliseconds = null,
    ) {
        if ($maxAttempts < 1 || ($maxElapsedMilliseconds !== null && $maxElapsedMilliseconds < 1)) {
            throw new InvalidArgumentException('Attempt limit and configured time budget must be positive.');
        }
        $this->backoff = $backoff ?? self::defaultBackoff();
    }

    /** The built-in strategy is immutable and uses only the native random source. */
    private static function defaultBackoff(): BackoffInterface
    {
        /** @var JitteredBackoff $strategy */
        static $strategy = new JitteredBackoff(new FixedBackoff(100), new SymmetricJitter(), 10_000);
        return $strategy;
    }
}
