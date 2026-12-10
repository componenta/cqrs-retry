<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\SleeperInterface;
use Componenta\Retry\MonotonicClockInterface;
use Componenta\Retry\CallbackCondition;
use Componenta\Retry\RetryAttempt;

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


#[Retry(maxAttempts: 4, backoff: new FixedBackoff(4), maxElapsedMilliseconds: 10, when: static function (Throwable $failure, OperationInterface $operation, int $attempt): bool {
    $operation->command->decisions[] = $attempt;
    return true;
})]
final class BudgetedRetryCommand
{
    public array $decisions = [];
}

it('honors the command elapsed budget including handler work and waiting', function (): void {
    $clock = new class implements MonotonicClockInterface {
        public int $now = 0;
        public function nowMilliseconds(): int { return $this->now; }
    };
    $sleeper = new class ($clock) implements SleeperInterface {
        public array $waits = [];
        public function __construct(private MonotonicClockInterface $clock) {}
        public function sleep(int $milliseconds): void
        {
            $this->waits[] = $milliseconds;
            $this->clock->now += $milliseconds;
        }
    };
    $operation = Operation::create(new BudgetedRetryCommand());
    $first = new RuntimeException('first attempt');
    $last = new RuntimeException('last admitted attempt');
    $handler = new class ($clock, $operation, [$first, $last]) implements OperationHandlerInterface {
        public array $starts = [];
        public function __construct(private MonotonicClockInterface $clock, private OperationInterface $original, private array $failures) {}

        public function handle(OperationInterface $operation): OperationInterface
        {
            expect($operation)->toBe($this->original);
            $this->starts[] = $this->clock->nowMilliseconds();
            $this->clock->now += 2;
            throw $this->failures[count($this->starts) - 1];
        }
    };
    $middleware = new RetryMiddleware(
        new ReflectionCommandMetadataProvider(),
        executor: new RetryExecutor($sleeper, $clock),
    );
    try {
        $middleware->execute($operation, $handler);
        test()->fail('Expected the last admitted failure when the next delay exceeds the remaining budget.');
    } catch (RuntimeException $error) {
        expect($error)->toBe($last);
    }
    expect($handler->starts)->toBe([0, 6])
        ->and($sleeper->waits)->toBe([4])
        ->and($clock->now)->toBe(8)
        ->and($operation->command->decisions)->toBe([1, 2]);
});

#[Retry(maxAttempts: 2, backoff: new FixedBackoff(0))]
final class SharedClassifierCommand {}

it('uses the injected core classifier only for a failed attempt with a remaining retry', function (bool $allow): void {
    $operation = Operation::create(new SharedClassifierCommand());
    $first = new RuntimeException('first');
    $last = new RuntimeException('last');
    $classified = [];
    $condition = new CallbackCondition(static function (RetryAttempt $attempt) use (&$classified, $allow): bool {
        $classified[] = [$attempt->attemptNumber, $attempt->exception];
        return $allow;
    });
    $middleware = new RetryMiddleware(new ReflectionCommandMetadataProvider(), condition: $condition);
    $handler = new class ($operation, $first, $last) implements OperationHandlerInterface {
        public int $calls = 0;
        public function __construct(private OperationInterface $original, private Throwable $first, private Throwable $last) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            expect($operation)->toBe($this->original);
            throw ++$this->calls === 1 ? $this->first : $this->last;
        }
    };
    try {
        $middleware->execute($operation, $handler);
        test()->fail('Expected the original terminal failure.');
    } catch (RuntimeException $error) {
        expect($error)->toBe($allow ? $last : $first);
    }
    expect($classified)->toBe([[1, $first]])->and($handler->calls)->toBe($allow ? 2 : 1);
})->with([false, true]);
