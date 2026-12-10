<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Middleware;

use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Command\Exception\RetryConditionException;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\Retry\CallbackCondition;
use Componenta\Retry\RetryAttempt;
use Componenta\Retry\RetryConditionInterface;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\RetryOnException;
use Componenta\Retry\RetryPolicy;
use Throwable;
use TypeError;

/** Adapts command metadata and eligibility to the shared synchronous retry executor. */
final readonly class RetryMiddleware implements MiddlewareInterface
{
    public function __construct(
        private CommandMetadataProviderInterface $metadata,
        private RetryExecutor $executor = new RetryExecutor(),
        private RetryConditionInterface $condition = new RetryOnException(RetryableExceptionInterface::class),
    ) {}

    public function execute(OperationInterface $operation, OperationHandlerInterface $handler): OperationInterface
    {
        $retry = $this->metadata->get($operation->command, Retry::class);
        if ($retry === null) {
            return $handler->handle($operation);
        }

        // RetryExecutor classifies every outcome; CQRS predicates are eligible
        // only after a failure when another attempt remains.
        $condition = new CallbackCondition(function (RetryAttempt $attempt) use ($operation, $retry): bool {
            if ($attempt->exception === null || $attempt->attemptNumber >= $retry->maxAttempts) {
                return false;
            }
            return $retry->when === null
                ? $this->condition->shouldRetry($attempt)
                : $this->classify($retry, $attempt->exception, $operation, $attempt->attemptNumber);
        });
        $policy = new RetryPolicy(
            $retry->maxAttempts,
            $retry->backoff,
            $condition,
            $retry->maxElapsedMilliseconds,
        );

        return $this->executor->execute(static fn (): OperationInterface => $handler->handle($operation), $policy);
    }

    private function classify(
        Retry $retry,
        Throwable $failure,
        OperationInterface $operation,
        int $failedAttempt,
    ): bool {
        $when = $retry->when;
        if ($when === null) {
            throw new \LogicException('Expected an explicit CQRS retry condition.');
        }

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
