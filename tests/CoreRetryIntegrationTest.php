<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\BackoffInterface;
use Componenta\CQRS\Command\Metadata\ReflectionCommandMetadataProvider;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\CQRS\Tests\Fixture\CallbackSleeper;
use Componenta\Retry\RetryExecutor;
use Componenta\Clock\SleeperInterface;
use Componenta\Clock\ManualMonotonicClock;
use Componenta\Retry\CallbackCondition;
use Componenta\Retry\RetryAttempt;

#[Retry(when: static function (Throwable $failure, OperationInterface $operation, int $attempt): bool {
    return $attempt === 1;
})]
final class CoreRetryCommand {}

it('executes CQRS retries through an injected shared retry executor', function (): void {
    $clock = new ManualMonotonicClock();
    $sleeper = new class ($clock) implements SleeperInterface {
        public array $waits = [];
        public function __construct(private ManualMonotonicClock $clock) {}
        public function sleepMicroseconds(int $microseconds): void {
            $this->waits[] = intdiv($microseconds, 1000);
            $this->clock->advance($microseconds * 1000);
        }
    };
    $middleware = new RetryMiddleware(new ReflectionCommandMetadataProvider(), executor: new RetryExecutor($sleeper, $clock));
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
    $clock = new ManualMonotonicClock();
    $sleeper = new class ($clock) implements SleeperInterface {
        public array $waits = [];
        public function __construct(private ManualMonotonicClock $clock) {}
        public function sleepMicroseconds(int $microseconds): void
        {
            $this->waits[] = intdiv($microseconds, 1000);
            $this->clock->advance($microseconds * 1000);
        }
    };
    $operation = Operation::create(new BudgetedRetryCommand());
    $first = new RuntimeException('first attempt');
    $last = new RuntimeException('last admitted attempt');
    $handler = new class ($clock, $operation, [$first, $last]) implements OperationHandlerInterface {
        public array $starts = [];
        public function __construct(private ManualMonotonicClock $clock, private OperationInterface $original, private array $failures) {}

        public function handle(OperationInterface $operation): OperationInterface
        {
            expect($operation)->toBe($this->original);
            $this->starts[] = intdiv($this->clock->nowNanoseconds(), 1_000_000);
            $this->clock->advance(2_000_000);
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
        ->and($clock->nowNanoseconds())->toBe(8_000_000)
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


#[Retry(maxAttempts: 2, backoff: new FixedBackoff(PHP_INT_MAX), maxElapsedMilliseconds: PHP_INT_MAX)]
final class MaximumBudgetRetryCommand {}

it('does not narrow a configured large delay or admit work at the budget boundary', function (): void {
    $clock = new ManualMonotonicClock();
    $sleeper = new class implements SleeperInterface {
        public int $calls = 0;
        public function sleepMicroseconds(int $microseconds): void
        {
            ++$this->calls;
            throw new LogicException('A delay at the budget boundary must not be scheduled.');
        }
    };
    $failure = new RuntimeException('original failure');
    $handler = new class ($failure) implements OperationHandlerInterface {
        public int $calls = 0;
        public function __construct(private Throwable $failure) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            throw $this->failure;
        }
    };
    $middleware = new RetryMiddleware(new ReflectionCommandMetadataProvider(),
        executor: new RetryExecutor($sleeper, $clock),
        condition: new CallbackCondition(static fn (RetryAttempt $attempt): bool => true),
    );
    expect(fn () => $middleware->execute(Operation::create(new MaximumBudgetRetryCommand()), $handler))->toThrow($failure);
    expect($handler->calls)->toBe(1)->and($sleeper->calls)->toBe(0);
});


#[Retry]
final class DefaultPolicyRetryCommand {}

it('uses the documented default wait bounds and stops scheduling after the successful third attempt', function (): void {
    $waits = [];
    $handler = new class implements OperationHandlerInterface {
        public int $calls = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            if (++$this->calls < 3) {
                throw new RuntimeException('retryable');
            }
            return $operation;
        }
    };
    $operation = Operation::create(new DefaultPolicyRetryCommand());
    $middleware = new RetryMiddleware(
        new ReflectionCommandMetadataProvider(),
        executor: CallbackSleeper::executor(static function (int $delay) use (&$waits): void { $waits[] = $delay; }),
        condition: new CallbackCondition(static fn (RetryAttempt $attempt): bool => $attempt->exception instanceof RuntimeException),
    );
    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($handler->calls)->toBe(3)
        ->and($waits)->toHaveCount(2);
    foreach ($waits as $delay) {
        expect($delay)->toBeGreaterThanOrEqual(75)->toBeLessThanOrEqual(125);
    }
});


final class InvocationLocalBackoff implements BackoffInterface
{
    private int $calls = 0;

    public function delayFor(int $retryOrdinal): int
    {
        return ++$this->calls;
    }
}

#[Retry(backoff: new InvocationLocalBackoff())]
final class StatefulBackoffCommand {}

it('does not share stateful command strategies across metadata resolutions', function (): void {
    $waits = [];
    $middleware = new RetryMiddleware(
        new ReflectionCommandMetadataProvider(),
        executor: CallbackSleeper::executor(static function (int $delay) use (&$waits): void { $waits[] = $delay; }),
        condition: new CallbackCondition(static fn (RetryAttempt $attempt): bool => $attempt->exception instanceof RuntimeException),
    );
    $operation = Operation::create(new StatefulBackoffCommand());
    for ($i = 0; $i < 3; ++$i) {
        $handler = new class implements OperationHandlerInterface {
            public int $calls = 0;
            public function handle(OperationInterface $operation): OperationInterface
            {
                if (++$this->calls === 1) {
                    throw new RuntimeException('retryable');
                }
                return $operation;
            }
        };
        expect($middleware->execute($operation, $handler))->toBe($operation)
            ->and($handler->calls)->toBe(2);
    }
    expect($waits)->toBe([1, 1, 1]);
});


#[Retry(maxElapsedMilliseconds: 1)]
final class DefaultBackoffWithBudgetCommand {}

it('honors an explicit budget even when the remaining configuration is default', function (): void {
    $failure = new RuntimeException('budgeted failure');
    $classified = [];
    $waits = [];
    $handler = new class ($failure) implements OperationHandlerInterface {
        public int $calls = 0;
        public function __construct(private Throwable $failure) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            throw $this->failure;
        }
    };
    $middleware = new RetryMiddleware(
        new ReflectionCommandMetadataProvider(),
        executor: CallbackSleeper::executor(static function (int $delay) use (&$waits): void { $waits[] = $delay; }),
        condition: new CallbackCondition(static function (RetryAttempt $attempt) use (&$classified): bool {
            $classified[] = $attempt->exception;
            return true;
        }),
    );
    try {
        $middleware->execute(Operation::create(new DefaultBackoffWithBudgetCommand()), $handler);
        test()->fail('Expected the original failure before any wait.');
    } catch (RuntimeException $error) {
        expect($error)->toBe($failure);
    }
    expect($handler->calls)->toBe(1)->and($classified)->toBe([$failure])->and($waits)->toBe([]);
});

it('keeps stateful fallback decisions and terminal outcomes local to each default command dispatch', function (): void {
    $first = new RuntimeException('retry first');
    $second = new RuntimeException('decline second');
    $waits = [];
    $decisions = [];
    $middleware = new RetryMiddleware(
        new ReflectionCommandMetadataProvider(),
        executor: CallbackSleeper::executor(static function (int $delay) use (&$waits): void { $waits[] = $delay; }),
        condition: new CallbackCondition(static function (RetryAttempt $attempt) use (&$decisions, $first): bool {
            $decisions[] = [$attempt->attemptNumber, $attempt->exception];
            return $attempt->exception === $first;
        }),
    );
    $operations = [Operation::create(new DefaultPolicyRetryCommand()), Operation::create(new DefaultPolicyRetryCommand())];
    foreach ([$first, $second] as $i => $failure) {
        $operation = $operations[$i];
        $handler = new class ($operation, $failure) implements OperationHandlerInterface {
            public int $calls = 0;
            public function __construct(private OperationInterface $expected, private Throwable $failure) {}
            public function handle(OperationInterface $operation): OperationInterface
            {
                expect($operation)->toBe($this->expected);
                if (++$this->calls === 1) {
                    throw $this->failure;
                }
                return $operation;
            }
        };
        if ($i === 0) {
            expect($middleware->execute($operation, $handler))->toBe($operation);
            expect($handler->calls)->toBe(2);
        } else {
            try {
                $middleware->execute($operation, $handler);
                test()->fail('Expected the declined failure.');
            } catch (RuntimeException $error) {
                expect($error)->toBe($failure);
            }
            expect($handler->calls)->toBe(1);
        }
    }
    expect($decisions)->toBe([[1, $first], [1, $second]])->and($waits)->toHaveCount(1);
    expect($waits[0])->toBeGreaterThanOrEqual(75)->toBeLessThanOrEqual(125);
});


#[Retry(maxAttempts: 1)]
final class SingleAttemptDefaultBackoffCommand {}

it('retains the single-attempt limit with the built-in strategy', function (): void {
    $failure = new RuntimeException('single attempt');
    $classified = 0;
    $waits = [];
    $handler = new class ($failure) implements OperationHandlerInterface {
        public int $calls = 0;
        public function __construct(private Throwable $failure) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->calls;
            throw $this->failure;
        }
    };
    $middleware = new RetryMiddleware(
        new ReflectionCommandMetadataProvider(),
        executor: CallbackSleeper::executor(static function (int $delay) use (&$waits): void { $waits[] = $delay; }),
        condition: new CallbackCondition(static function (RetryAttempt $attempt) use (&$classified): bool {
            ++$classified;
            return true;
        }),
    );
    try {
        $middleware->execute(Operation::create(new SingleAttemptDefaultBackoffCommand()), $handler);
        test()->fail('Expected the original single-attempt failure.');
    } catch (RuntimeException $error) {
        expect($error)->toBe($failure);
    }
    expect($handler->calls)->toBe(1)->and($classified)->toBe(0)->and($waits)->toBe([]);
});
