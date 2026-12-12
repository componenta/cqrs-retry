# Componenta CQRS Retry

Synchronous command retries using Componenta Retry and Backoff. Requires 64-bit PHP 8.5.13+, CQRS 5, Config 4.1, Retry 2.x and Backoff 1.x. [Русская документация](README.ru.md).

## Installation and registration

`RetryMiddlewareFactory` accepts `Componenta\Config\ContainerValue` and checks the registered `CommandMetadataProviderInterface` service.

```bash
composer require componenta/cqrs-retry
```

Register the CQRS and CQRS Retry config providers, and add `Componenta\CQRS\Command\Middleware\RetryMiddleware` to the command pipeline.

```php
use Componenta\Backoff\ExponentialBackoff;
use Componenta\Backoff\JitteredBackoff;
use Componenta\Backoff\SymmetricJitter;
use Componenta\CQRS\Retry\Attribute\Retry;

#[Retry(
    maxAttempts: 3,
    backoff: new JitteredBackoff(new ExponentialBackoff(100, 1_000), new SymmetricJitter(), 1_000),
    maxElapsedMilliseconds: 5_000,
)]
final readonly class RefreshRecord
{
    public function __construct(public string $recordId) {}
}
```

## Metadata

| Argument | Default | Contract |
|---|---|---|
| `maxAttempts` | `3` | Positive total handler invocation limit, including the first call. |
| `backoff` | Fixed 100 ms with 25% symmetric jitter | A shared BackoffInterface implementation. Omitted or null selects the default; its attainable delay is 75–125 ms. |
| `when` | `null` | Optional command-aware replacement classifier. |
| `maxElapsedMilliseconds` | `null` | Optional positive retry-admission time budget, not an execution timeout. |

With no Retry attribute, the handler runs once. By default, only thrown exceptions implementing `Componenta\CQRS\Command\Exception\RetryableExceptionInterface` are eligible. This marker extends Throwable. To select a different default classifier or use controlled waiting, inject the shared RetryConditionInterface and RetryExecutor into the middleware constructor. For example, use RetryOnException with the marker and explicit application exception types. No second sleep, jitter or retry algorithm exists in this package.

## Command conditions

```php
use Componenta\Backoff\FixedBackoff;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Retry\Attribute\Retry;

#[Retry(maxAttempts: 3, backoff: new FixedBackoff(100), when: self::mayRepeat(...))]
final readonly class RefreshSnapshot
{
    private static function mayRepeat(Throwable $failure, OperationInterface $operation, int $failedAttempt): bool
    {
        return $failure instanceof TemporaryReadFailure;
    }
}
```

The example's TemporaryReadFailure is application-defined. An explicit condition replaces the configured default classifier. Its signature is Closure(Throwable, OperationInterface, int): bool. The arguments are the original thrown object, original operation and one-based failed attempt number. A successful outcome or final allowed failure never invokes the application condition. The callback runs during dispatch, not metadata discovery, and must return an actual boolean. Reassignment of callback arguments cannot change executor state. Shared command objects remain mutable. Native first-class callable scope is preserved; inline attribute callbacks must be capture-free static functions.

Condition failures raise RetryConditionException with the original handler failure, condition failure and primary previous exception. Scheduling and injected clock/sleeper failures propagate without reclassification. The default classifier is the shared core classifier; its own failures likewise propagate.

## Timing, ownership and migration

Backoff receives the one-based retry ordinal. Jitter, cap and rounding belong to the chosen strategy. ExponentialBackoff computes the final ordinal interval, rather than truncating every previous interval: 5 ms at factor 1.5 gives 5, 7, 11 ms. Integer multiplication and percentage bounds use the core arithmetic, correcting former float precision loss. The old scalar scheduling and middleware sleep/random configuration are removed; use FixedBackoff, ExponentialBackoff, JitteredBackoff and an injected executor instead.

The elapsed budget includes work, classification, delay calculation and waiting. A candidate delay equal to or above remaining budget is rejected. Running operations cannot be interrupted. Every invocation receives the same original operation; a successful result is returned exactly and a terminal handler throwable is rethrown unchanged. A retry is not a transaction rollback or idempotency guarantee.

The application owns middleware order. Retry outside transaction/lock enters them again for each attempt; transaction/lock outside retry surrounds the attempts. Do not retry indeterminate side effects without reconciliation or a stable idempotency contract.

## Development

Run composer test and composer analyse. The [unification contract](docs/specifications/retry-unification.md) and [verification record](docs/development/integration.md) explain the breaking API and evidence. This branch is not a published release.

The next-major Retry dependency (^2.0) is provisional. This branch is tested against exact unpublished Retry commit `27aeb1ab0cac219f75712794cb91d4bf05ceac80` and Clock commit `728700c39c9524abb3e13b954aab1b21bdd35151` with the shared Clock 2.1 contracts. The CI path repository is local to the disposable checkout and is not committed in the production manifest.

The built-in default Backoff is immutable and may be shared between metadata instances. Explicit strategy instances are retained as supplied; reflection metadata creates fresh attribute instances, and the middleware does not cache application-defined strategies or callback results.
