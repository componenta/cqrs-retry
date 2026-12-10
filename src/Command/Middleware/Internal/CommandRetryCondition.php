<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Middleware\Internal;

use Closure;
use LogicException;
use Componenta\CQRS\Command\Exception\RetryConditionException;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\Retry\RetryAttempt;
use Componenta\Retry\RetryConditionInterface;
use Throwable;
use TypeError;

/** @internal Adapts the invocation-local CQRS predicate to the shared classifier. */
final readonly class CommandRetryCondition implements RetryConditionInterface
{
    public function __construct(
        private ?OperationInterface $operation,
        private Retry $retry,
        private RetryConditionInterface $fallback,
    ) {}

    /** @param RetryAttempt<mixed> $attempt */
    public function shouldRetry(RetryAttempt $attempt): bool
    {
        if ($attempt->exception === null || $attempt->attemptNumber >= $this->retry->maxAttempts) {
            return false;
        }

        $when = $this->retry->when;
        return $when === null
            ? $this->fallback->shouldRetry($attempt)
            : $this->classify(
                $when,
                $attempt->exception,
                $this->operation ?? throw new LogicException('A command callback requires an invocation operation.'),
                $attempt->attemptNumber,
            );
    }

    /** @param Closure(Throwable, OperationInterface, int): bool $when */
    private function classify(
        Closure $when,
        Throwable $failure,
        OperationInterface $operation,
        int $failedAttempt,
    ): bool {
        // Preserve the original values if application code reassigns its argument slots.
        $failureInput = $failure;
        $operationInput = $operation;
        $attemptInput = $failedAttempt;

        try {
            /** @var mixed $decision */
            $decision = $when($failureInput, $operationInput, $attemptInput);
            if (!is_bool($decision)) {
                throw new TypeError('Retry condition must return bool.');
            }

            return $decision;
        } catch (Throwable $conditionFailure) {
            throw new RetryConditionException($failure, $conditionFailure, $failedAttempt);
        }
    }
}
