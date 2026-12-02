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
use Componenta\CQRS\Command\Middleware\RetrySleepProbe;

require_once dirname(__DIR__, 2) . '/Fixture/RetrySleepProbe.php';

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
        metadata: retryTestMetadata(new Retry(attempts: 2, delayMs: 0)),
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
        retryTestMetadata(new Retry(attempts: 4, delayMs: $delayMs, multiplier: $multiplier, maxDelayMs: $maxDelayMs)),
        jitter: false,
        sleep: static function (int $milliseconds) use (&$waits): void {
            $waits[] = $milliseconds;
        },
        randomInt: static function (int $min, int $max): int {
            throw new LogicException('Jitter is disabled.');
        },
    );

    $result = $middleware->execute(Operation::create(new stdClass()), $handler);

    expect($result->result?->value)->toBe('completed')
        ->and($handler->attempts)->toBe(4)
        ->and($waits)->toBe($expectedDelays);
})->with([
    'growing backoff' => [5, 2.0, 12, [5, 10, 12]],
    'rounding boundary' => [9, 1.2, 10, [9, 10, 10]],
    'round each wait separately' => [5, 1.5, 100, [5, 7, 10]],
    'round a large wait with native float precision' => [
        3_002_399_751_580_331,
        3.0,
        9_223_372_036_854_775,
        [3_002_399_751_580_331, 9_007_199_254_740_992, 9_223_372_036_854_775],
    ],
    'round a large fixed wait with native float precision' => [
        9_007_199_254_740_995,
        1.0,
        9_223_372_036_854_775,
        [9_007_199_254_740_995, 9_007_199_254_740_996, 9_007_199_254_740_996],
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
        retryTestMetadata(new Retry(attempts: 2, delayMs: $base, maxDelayMs: $cap)),
        sleep: static function (int $milliseconds) use (&$waits): void {
            $waits[] = $milliseconds;
        },
        randomInt: static function (int $min, int $max) use ($upper, &$ranges): int {
            $ranges[] = [$min, $max];
            return $upper ? $max : $min;
        },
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
    'large float jitter boundary' => [
        false,
        6_755_399_441_055_746,
        9_007_199_254_740_995,
        9_223_372_036_854_775,
        [-2_251_799_813_685_249, 2_251_799_813_685_249],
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
        retryTestMetadata(new Retry(attempts: 2, delayMs: 7)),
        jitter: false,
        sleep: static function (int $milliseconds) use (&$waits): void {
            $waits[] = $milliseconds;
        },
    );

    expect(fn () => $middleware->execute(Operation::create(new stdClass()), $handler))->toThrow($failure);
    expect($handler->attempts)->toBe(2)->and($waits)->toBe([7]);
});

it('rejects non-finite retry multipliers', function (float $multiplier): void {
    expect(fn () => new Retry(multiplier: $multiplier))
        ->toThrow(InvalidArgumentException::class, 'finite');
})->with([NAN, INF, -INF]);

it('rejects invalid retryable exception declarations', function (array $exceptions): void {
    expect(fn () => new RetryMiddleware(retryTestMetadata(), $exceptions))
        ->toThrow(InvalidArgumentException::class, 'Throwable class or interface');
})->with([
    'non-throwable class' => [[stdClass::class]],
    'empty class' => [['']],
]);

it('rejects associative retryable exception declarations', function (): void {
    expect(fn () => new RetryMiddleware(
        retryTestMetadata(),
        ['exception' => RuntimeException::class],
    ))->toThrow(InvalidArgumentException::class, 'must be a list');
});

it('rejects delays that cannot be converted safely to microseconds', function (): void {
    expect(fn () => new Retry(maxDelayMs: PHP_INT_MAX))
        ->toThrow(InvalidArgumentException::class, 'too large');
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
        'single attempt' => retryTestMetadata(new Retry(attempts: 1)),
        default => retryTestMetadata(new Retry(attempts: 3)),
    };
    $middleware = new RetryMiddleware(
        $metadata,
        retryableExceptions: $scenario === 'not configured' ? [InvalidArgumentException::class] : [],
        jitter: false,
        sleep: static function (int $delay) use (&$waits): void { $waits[] = $delay; },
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
        retryTestMetadata(new Retry(attempts: 2, delayMs: 5)),
        [DomainException::class],
        jitter: false,
        sleep: static function (int $delay) use (&$waits): void { $waits[] = $delay; },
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


it('converts the configured default retry wait from milliseconds into microseconds', function (bool $jitter, int $delayMs, int $expectedMicroseconds): void {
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
    $operation = Operation::create(new stdClass());
    RetrySleepProbe::$waits = [];
    try {
        $result = (new RetryMiddleware(
            retryTestMetadata(new Retry(attempts: 2, delayMs: $delayMs)),
            jitter: $jitter,
        ))->execute($operation, $handler);
        expect($result)->toBe($operation)
            ->and($handler->attempts)->toBe(2)
            ->and(RetrySleepProbe::$waits)->toBe([$expectedMicroseconds]);
    } finally {
        RetrySleepProbe::$waits = null;
    }
})->with([
    'no jitter' => [false, 7, 7000],
    'singleton native jitter range' => [true, 3, 3000],
]);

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
        retryTestMetadata(new Retry(attempts: 2, delayMs: 0, maxDelayMs: 0)),
        sleep: static function (int $delay) use (&$waits): void { $waits[] = $delay; },
        randomInt: static function (int $min, int $max) use (&$randomCalls): int {
            ++$randomCalls;
            return 0;
        },
    );
    $operation = Operation::create(new stdClass());
    expect($middleware->execute($operation, $handler))->toBe($operation)
        ->and($handler->attempts)->toBe(2)
        ->and($randomCalls)->toBe(0)
        ->and($waits)->toBe([]);
});
