# Componenta CQRS Retry

Middleware повторного выполнения команд через единые Componenta Retry и Backoff. Требуются 64-битный PHP 8.5.13+, CQRS 5, Config 4.1, Retry 2.x и Backoff 1.x. Ветка унификации не опубликована.

## Подключение

`RetryMiddlewareFactory` принимает `Componenta\Config\ContainerValue` и проверяет тип сервиса `CommandMetadataProviderInterface`.

Зарегистрируйте провайдеры CQRS и CQRS Retry, добавьте RetryMiddleware в цепочку команд.

```php
use Componenta\Backoff\ExponentialBackoff;
use Componenta\CQRS\Retry\Attribute\Retry;

#[Retry(maxAttempts: 3, backoff: new ExponentialBackoff(100, 1000), maxElapsedMilliseconds: 5000)]
final readonly class RefreshRecord {}
```

maxAttempts — общее число попыток, включая первую. По умолчанию 3. backoff — стратегия BackoffInterface, по умолчанию фиксированные 100 мс с симметричным jitter ±25%. maxElapsedMilliseconds — необязательный положительный временной бюджет для допуска новых попыток, а не таймаут выполнения.

when — необязательный Closure(Throwable, OperationInterface, int): bool. Он заменяет общий классификатор, получает исходное исключение, исходную операцию и номер неудачной попытки. Не вызывается при успехе и на последней разрешённой попытке. По умолчанию повторяются исключения с RetryableExceptionInterface. Для настройки общего классификатора используйте RetryConditionInterface и RetryOnException, для сна и часов — RetryExecutor. Ошибки callback сохраняют оба исключения в RetryConditionException; сбои планирования не классифицируются как ошибки команды.

Старые параметры delayMs, multiplier, maxDelayMs и отдельные настройки sleep/random/jitter удалены. Расчёт задержек делегирован Backoff по номеру повтора: 5 мс × 1,5 дают 5, 7, 11, а не 5, 7, 10. Устранена потеря точности прежних целочисленных вычислений через float.

Все попытки получают исходную операцию, успешный результат возвращается без замены, окончательное исключение пробрасывается без изменения. Бюджет не прерывает выполняющуюся команду. Порядок Retry относительно транзакций и блокировок задаётся приложением. Повтор не обеспечивает откат или идемпотентность.

Проверки: composer test, composer analyse. [Документация](README.md) и [контракт унификации](docs/specifications/retry-unification.md).

Зависимость Retry ^2.0 предварительная. CI использует точный неопубликованный исходный checkout и общие контракты Clock 2.x. Релиз не опубликован.
