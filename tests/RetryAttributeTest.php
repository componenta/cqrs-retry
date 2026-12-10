<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\Backoff\BackoffInterface;
use Componenta\CQRS\Retry\Attribute\Retry;

it('exposes the shared backoff strategy and preserves configured attempt and time limits', function (): void {
    $default = new Retry();
    expect($default->maxAttempts)->toBe(3)
        ->and($default->backoff)->toBeInstanceOf(BackoffInterface::class)
        ->and($default->when)->toBeNull()
        ->and($default->maxElapsedMilliseconds)->toBeNull();

    $strategy = new FixedBackoff(0);
    $minimum = new Retry(maxAttempts: 1, backoff: $strategy, maxElapsedMilliseconds: 1);
    expect($minimum->maxAttempts)->toBe(1)
        ->and($minimum->backoff)->toBe($strategy)
        ->and($minimum->maxElapsedMilliseconds)->toBe(1);
});

it('rejects nonpositive attempt and elapsed-time limits', function (array $arguments): void {
    expect(fn () => new Retry(...$arguments))->toThrow(InvalidArgumentException::class, 'must be positive');
})->with([
    'zero attempts' => [['maxAttempts' => 0]],
    'negative attempts' => [['maxAttempts' => -1]],
    'zero elapsed budget' => [['maxElapsedMilliseconds' => 0]],
    'negative elapsed budget' => [['maxElapsedMilliseconds' => -1]],
]);
