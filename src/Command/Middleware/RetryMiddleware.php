<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Middleware;

use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Middleware\Internal\CommandRetryCondition;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\Retry\RetryConditionInterface;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\RetryOnException;
use Componenta\Retry\RetryPolicy;

/** Adapts command metadata and eligibility to the shared synchronous retry executor. */
final readonly class RetryMiddleware implements MiddlewareInterface
{
    private RetryPolicy $defaultPolicy;

    public function __construct(
        private CommandMetadataProviderInterface $metadata,
        private RetryExecutor $executor = new RetryExecutor(),
        private RetryConditionInterface $condition = new RetryOnException(RetryableExceptionInterface::class),
    ) {
        $this->defaultPolicy = $this->createPolicy(null, new Retry());
    }

    public function execute(OperationInterface $operation, OperationHandlerInterface $handler): OperationInterface
    {
        $retry = $this->metadata->get($operation->command, Retry::class);
        if ($retry === null) {
            return $handler->handle($operation);
        }

        // The built-in strategy is the only one shared across metadata
        // instances. Never retain custom strategy or invocation objects.
        $policy = $retry->maxAttempts === $this->defaultPolicy->maxAttempts
            && $retry->backoff === $this->defaultPolicy->backoff
            && $retry->when === null
            && $retry->maxElapsedMilliseconds === null
            ? $this->defaultPolicy
            : $this->createPolicy($operation, $retry);

        return $this->executor->execute(static fn (): OperationInterface => $handler->handle($operation), $policy);
    }

    private function createPolicy(?OperationInterface $operation, Retry $retry): RetryPolicy
    {
        return new RetryPolicy(
            $retry->maxAttempts,
            $retry->backoff,
            new CommandRetryCondition($operation, $retry, $this->condition),
            $retry->maxElapsedMilliseconds,
        );
    }
}
