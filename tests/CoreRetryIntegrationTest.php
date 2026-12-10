<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\SleeperInterface;

#[Retry(when: static function (Throwable $failure, OperationInterface $operation, int $attempt): bool {
    return $attempt === 1;
})]
final class CoreRetryCommand {}

it('executes CQRS retries through an injected shared retry executor', function (): void {
    $sleeper = new class implements SleeperInterface {
        public array $waits = [];
        public function sleep(int $milliseconds): void { $this->waits[] = $milliseconds; }
    };
    $middleware = new RetryMiddleware(new ReflectionCommandMetadataProvider(), executor: new RetryExecutor($sleeper));
    $operation = Operation::create(new CoreRetryCommand());
    $handler = new class implements OperationHandlerInterface {
        public int $calls = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            if (++$this->calls === 1) {
                throw new RuntimeException('transient');
            }
            return $operation;
        }
    };
    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($handler->calls)->toBe(2)
        ->and($sleeper->waits)->toHaveCount(1);
    expect($sleeper->waits[0])->toBeGreaterThanOrEqual(75)->toBeLessThanOrEqual(125);
});
