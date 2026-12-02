<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Middleware;

use Closure;
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Command\Exception\RetryConditionException;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use InvalidArgumentException;
use LogicException;
use Throwable;
use TypeError;

/**
 * Retries command execution on transient failures.
 *
 * Commands must be marked with #[Retry]. An explicit when condition replaces
 * the default marker/configured-list classifier, within the same attempt bound.
 *
 * Middleware ordering is application configuration. When transaction middleware
 * is inside retry, each attempt gets its own transaction. When retry is inside
 * transaction, all attempts share the surrounding transaction.
 */
final readonly class RetryMiddleware implements MiddlewareInterface
{
    private const int MAX_EXACT_FLOAT_INTEGER = 9_007_199_254_740_992;

    /** @var list<class-string<Throwable>> */
    private array $retryableExceptions;
    /** @var Closure(int): void */
    private Closure $sleep;
    /** @var Closure(int, int): int */
    private Closure $randomInt;
    private ?SymmetricJitter $nativeJitter;

    /**
     * @param array<array-key, mixed> $retryableExceptions
     *        Additional exception classes to retry (besides RetryableExceptionInterface)
     * @param bool $jitter Add random jitter to delay (±25%) to prevent thundering herd
     * @param (Closure(int): void)|null $sleep Wait for the supplied number of milliseconds.
     * @param (Closure(int, int): int)|null $randomInt Choose an integer in the inclusive supplied range.
     */
    public function __construct(
        private CommandMetadataProviderInterface $metadata,
        array $retryableExceptions = [],
        private bool $jitter = true,
        ?Closure $sleep = null,
        ?Closure $randomInt = null,
    ) {
        if (!array_is_list($retryableExceptions)) {
            throw new InvalidArgumentException('Retryable exceptions must be a list.');
        }

        $validatedExceptions = [];

        foreach ($retryableExceptions as $index => $exception) {
            if (!is_string($exception)
                || trim($exception) === ''
                || !is_a($exception, Throwable::class, true)
            ) {
                throw new InvalidArgumentException(sprintf(
                    'Retryable exception at index %s must be a Throwable class or interface.',
                    (string) $index,
                ));
            }

            /** @var class-string<Throwable> $exception */
            $validatedExceptions[] = $exception;
        }

        $this->retryableExceptions = $validatedExceptions;
        $this->sleep = $sleep ?? static function (int $milliseconds): void {
            usleep($milliseconds * 1000);
        };
        $this->randomInt = $randomInt ?? random_int(...);
        $this->nativeJitter = $jitter && $randomInt === null
            ? new SymmetricJitter(randomInt: $this->randomInt)
            : null;
    }

    public function execute(OperationInterface $operation, OperationHandlerInterface $handler): OperationInterface
    {
        $retry = $this->metadata->get($operation->command, Retry::class);

        if ($retry === null) {
            return $handler->handle($operation);
        }

        return $this->executeWithRetry($operation, $handler, $retry);
    }

    private function executeWithRetry(
        OperationInterface $operation,
        OperationHandlerInterface $handler,
        Retry $retry,
    ): OperationInterface {
        $attempt = 0;
        $delayMs = $retry->delayMs;
        $backoff = null;

        while (true) {
            ++$attempt;

            try {
                return $handler->handle($operation);
            } catch (Throwable $e) {
                if ($attempt >= $retry->attempts || !$this->shouldRetry($retry, $e, $operation, $attempt)) {
                    throw $e;
                }

                // Scale only when a later failure actually needs another wait.
                if ($attempt > 1 && $delayMs > 0 && $delayMs < $retry->maxDelayMs) {
                    // Above 2^53 the original float step can round an integral product.
                    if ($retry->maxDelayMs > self::MAX_EXACT_FLOAT_INTEGER) {
                        $delayMs = self::nextFloatDelay($delayMs, $retry);
                    } elseif ($retry->multiplier !== 1.0) {
                        $backoff ??= new ExponentialBackoff($retry->delayMs, $retry->maxDelayMs, $retry->multiplier);
                        $delayMs = $backoff->nextDelay($delayMs);
                    }
                }

                $this->sleep($this->applyJitter($delayMs, $retry->maxDelayMs));
            }
        }
    }

    private function shouldRetry(
        Retry $retry,
        Throwable $failure,
        OperationInterface $operation,
        int $failedAttempt,
    ): bool {
        if ($retry->when === null) {
            return $this->isRetryable($failure);
        }

        // Preserve the original values if application code reassigns its argument slots.
        $failureInput = $failure;
        $operationInput = $operation;
        $attemptInput = $failedAttempt;

        try {
            /** @var mixed $decision */
            $decision = ($retry->when)($failureInput, $operationInput, $attemptInput);
            if (!is_bool($decision)) {
                throw new TypeError('Retry condition must return bool.');
            }

            return $decision;
        } catch (Throwable $conditionFailure) {
            throw new RetryConditionException($failure, $conditionFailure, $failedAttempt);
        }
    }

    private function isRetryable(Throwable $e): bool
    {
        if ($e instanceof RetryableExceptionInterface) {
            return true;
        }

        return array_any(
            $this->retryableExceptions,
            static fn (string $exceptionClass): bool => $e instanceof $exceptionClass,
        );
    }

    private function applyJitter(int $delayMs, int $maxDelayMs): int
    {
        if (!$this->jitter || $delayMs <= 0) {
            return min($maxDelayMs, max(0, $delayMs));
        }

        if ($this->nativeJitter !== null && $delayMs <= self::MAX_EXACT_FLOAT_INTEGER) {
            return $this->nativeJitter->apply($delayMs, $maxDelayMs);
        }

        // A custom source observes the existing bounds, result handling and exception behavior.
        $jitterRange = (int) ($delayMs * 0.25);
        $jittered = max(0, $delayMs + ($this->randomInt)(-$jitterRange, $jitterRange));

        return min($maxDelayMs, $jittered);
    }

    private static function nextFloatDelay(int $delayMs, Retry $retry): int
    {
        $scaled = $delayMs * $retry->multiplier;

        if (!is_finite($scaled) || $scaled >= $retry->maxDelayMs) {
            return $retry->maxDelayMs;
        }

        return (int) $scaled;
    }

    private function sleep(int $milliseconds): void
    {
        if ($milliseconds < 0 || $milliseconds > intdiv(PHP_INT_MAX, 1000)) {
            throw new LogicException('Retry sleep delay cannot be converted safely to microseconds.');
        }

        if ($milliseconds > 0) {
            ($this->sleep)($milliseconds);
        }
    }
}
