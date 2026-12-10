<?php

declare(strict_types=1);

use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\CQRS\Tests\Fixture\CallbackSleeper;
use Componenta\Retry\RetryExecutor;
use Componenta\Retry\RetryOnException;

final class CqrsRetryableTestException extends RuntimeException implements RetryableExceptionInterface
{
}

function retryTestMetadata(?Retry $retry = null): CommandMetadataProviderInterface
{
    return new class ($retry) implements CommandMetadataProviderInterface {
        public function __construct(private readonly ?Retry $retry)
        {
        }

        public function get(object|string $command, string $attribute): ?object
        {
            return $attribute === Retry::class ? $this->retry : null;
        }
    };
}

it('uses command metadata and retries retryable command failures', function () {
    $attempts = new ArrayObject();
    $handler = new class ($attempts) implements OperationHandlerInterface {
        public function __construct(private readonly ArrayObject $attempts)
        {
        }

        public function handle(OperationInterface $operation): OperationInterface
        {
            $this->attempts[] = 'attempt';

            if ($this->attempts->count() === 1) {
                throw new CqrsRetryableTestException();
            }

            return $operation->withResult(new OperationResult('ok'));
        }
    };

    $operation = (new RetryMiddleware(
        metadata: retryTestMetadata(new Retry(maxAttempts: 2, backoff: new FixedBackoff(0))),
    ))->execute(
        Operation::create(new stdClass()),
        $handler,
    );

    expect($operation->result?->value)->toBe('ok')
        ->and($attempts->count())->toBe(2);
});

it('applies capped backoff between real attempts and stops waiting after success', function (
    int $delayMs,
    float $multiplier,
    int $maxDelayMs,
    array $expectedDelays,
): void {
    $waits = [];
    $handler = new class () implements OperationHandlerInterface {
        public int $attempts = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            if (++$this->attempts < 4) {
                throw new CqrsRetryableTestException();
            }
            return $operation->withResult(new OperationResult('completed'));
        }
    };
    $middleware = new RetryMiddleware(
        retryTestMetadata(new Retry(maxAttempts: 4, backoff: new ExponentialBackoff($delayMs, $maxDelayMs, $multiplier))),
        executor: new RetryExecutor(new CallbackSleeper(static function (int $milliseconds) use (&$waits): void {
            $waits[] = $milliseconds;
        })),
    );

    $result = $middleware->execute(Operation::create(new stdClass()), $handler);

    expect($result->result?->value)->toBe('completed')
        ->and($handler->attempts)->toBe(4)
        ->and($waits)->toBe($expectedDelays);
})->with([
    'growing backoff' => [5, 2.0, 12, [5, 10, 12]],
    'rounding boundary' => [9, 1.2, 10, [9, 10, 10]],
    'ordinal rounding' => [5, 1.5, 100, [5, 7, 11]],
    'exact large integer factor' => [
        3_002_399_751_580_331,
        3.0,
        9_223_372_036_854_775,
        [3_002_399_751_580_331, 9_007_199_254_740_993, 9_223_372_036_854_775],
    ],
    'exact large constant interval' => [
        9_007_199_254_740_995,
        1.0,
        9_223_372_036_854_775,
        [9_007_199_254_740_995, 9_007_199_254_740_995, 9_007_199_254_740_995],
    ],
    'huge finite multiplier' => [1, PHP_FLOAT_MAX, 10, [1, 10, 10]],
    'zero delay' => [0, 2.0, 10, []],
]);

it('bounds the actual retry wait at the configured jitter endpoints', function (
    bool $upper,
    int $expectedWait,
    int $base = 100,
    int $cap = 100,
    array $expectedRange = [-25, 25],
): void {
    $waits = [];
    $ranges = [];
    $handler = new class () implements OperationHandlerInterface {
        public int $attempts = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            if (++$this->attempts === 1) {
                throw new CqrsRetryableTestException();
            }
            return $operation;
        }
    };
    $middleware = new RetryMiddleware(
        retryTestMetadata(new Retry(maxAttempts: 2, backoff: new JitteredBackoff(
            new FixedBackoff($base),
            new SymmetricJitter(randomInt: static function (int $min, int $max) use ($upper, &$ranges): int {
                $ranges[] = [$min, $max];
                return $upper ? $max : $min;
            }),
            $cap,
        ))),
        executor: new RetryExecutor(new CallbackSleeper(static function (int $milliseconds) use (&$waits): void {
            $waits[] = $milliseconds;
        })),
    );

    $operation = Operation::create(new stdClass());
    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($handler->attempts)->toBe(2)
        ->and($waits)->toBe([$expectedWait])
        ->and($ranges)->toBe([$expectedRange]);
})->with([
    'upper endpoint capped' => [true, 100],
    'lower endpoint' => [false, 75],
    'positive singleton range' => [true, 3, 3, 3, [0, 0]],
    'exact large jitter boundary' => [
        false,
        6_755_399_441_055_747,
        9_007_199_254_740_995,
        9_223_372_036_854_775,
        [-2_251_799_813_685_248, 2_251_799_813_685_248],
    ],
]);

it('propagates the exhausted failure without waiting again', function (): void {
    $waits = [];
    $failure = new CqrsRetryableTestException('exhausted');
    $handler = new class ($failure) implements OperationHandlerInterface {
        public int $attempts = 0;
        public function __construct(private Throwable $failure)
        {
        }
        public function handle(OperationInterface $operation): OperationInterface
        {
            ++$this->attempts;
            throw $this->failure;
        }
    };
    $middleware = new RetryMiddleware(
        retryTestMetadata(new Retry(maxAttempts: 2, backoff: new FixedBackoff(7))),
        executor: new RetryExecutor(new CallbackSleeper(static function (int $milliseconds) use (&$waits): void {
            $waits[] = $milliseconds;
        })),
    );

    expect(fn () => $middleware->execute(Operation::create(new stdClass()), $handler))->toThrow($failure);
    expect($handler->attempts)->toBe(2)->and($waits)->toBe([7]);
});

it('propagates the original failure without retrying when metadata or eligibility excludes retry', function (string $scenario): void {
    $failure = in_array($scenario, ['not retryable', 'not configured'], true)
        ? new DomainException('permanent failure')
        : new CqrsRetryableTestException('transient failure');
    $operation = Operation::create(new stdClass(), ['trace' => 'original']);
    $handler = new class ($failure) implements OperationHandlerInterface {
        public array $operations = [];
        public function __construct(private readonly Throwable $failure) {}
        public function handle(OperationInterface $operation): OperationInterface
        {
            $this->operations[] = $operation;
            throw $this->failure;
        }
    };
    $waits = [];
    $metadata = match ($scenario) {
        'not marked' => retryTestMetadata(),
        'single attempt' => retryTestMetadata(new Retry(maxAttempts: 1)),
        default => retryTestMetadata(new Retry(maxAttempts: 3)),
    };
    $middleware = new RetryMiddleware(
        $metadata,
        condition: new RetryOnException(RetryableExceptionInterface::class, InvalidArgumentException::class),
        executor: new RetryExecutor(new CallbackSleeper(static function (int $delay) use (&$waits): void { $waits[] = $delay; })),
    );
    try {
        $middleware->execute($operation, $handler);
        test()->fail('Expected the original failure.');
    } catch (RuntimeException|DomainException $caught) {
        expect($caught)->toBe($failure);
    }

    expect($handler->operations)->toBe([$operation])
        ->and($waits)->toBe([]);
})->with(['not marked', 'not retryable', 'not configured', 'single attempt']);

it('retries an explicitly configured throwable using the original operation each time', function (): void {
    $operation = Operation::create(new stdClass(), ['trace' => 'original']);
    $handler = new class implements OperationHandlerInterface {
        public array $operations = [];
        public function handle(OperationInterface $operation): OperationInterface
        {
            $this->operations[] = $operation;
            if (count($this->operations) === 1) {
                throw new DomainException('configured transient failure');
            }
            return $operation->withResult(new OperationResult(null));
        }
    };
    $waits = [];
    $middleware = new RetryMiddleware(
        retryTestMetadata(new Retry(maxAttempts: 2, backoff: new FixedBackoff(5))),
        condition: new RetryOnException(RetryableExceptionInterface::class, DomainException::class),
        executor: new RetryExecutor(new CallbackSleeper(static function (int $delay) use (&$waits): void { $waits[] = $delay; })),
    );
    $result = $middleware->execute($operation, $handler);

    expect($handler->operations)->toBe([$operation, $operation])
        ->and($waits)->toBe([5])
        ->and($operation->result)->toBeNull()
        ->and($result->result)->toBeInstanceOf(OperationResult::class)
        ->and($result->result->value)->toBeNull()
        ->and($result->id)->toBe($operation->id)
        ->and($result->createdAt)->toBe($operation->createdAt)
        ->and($result->attributes)->toBe($operation->attributes);
});


it('does not wait or call the jitter source for a retry with a zero delay', function (): void {
    $handler = new class implements OperationHandlerInterface {
        public int $attempts = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            if (++$this->attempts === 1) {
                throw new CqrsRetryableTestException();
            }
            return $operation;
        }
    };
    $randomCalls = 0;
    $waits = [];
    $middleware = new RetryMiddleware(
        retryTestMetadata(new Retry(maxAttempts: 2, backoff: new JitteredBackoff(
            new FixedBackoff(0),
            new SymmetricJitter(randomInt: static function () use (&$randomCalls): int { ++$randomCalls; return 0; }),
            0,
        ))),
        executor: new RetryExecutor(new CallbackSleeper(static function (int $delay) use (&$waits): void { $waits[] = $delay; })),
    );
    $operation = Operation::create(new stdClass());
    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($handler->attempts)->toBe(2)
        ->and($randomCalls)->toBe(0)
        ->and($waits)->toBe([]);
});
