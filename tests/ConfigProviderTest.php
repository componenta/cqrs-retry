<?php

declare(strict_types=1);

use Componenta\Backoff\FixedBackoff;
use Componenta\Config\Config;
use Componenta\Config\ConfigFactory;
use Componenta\Config\ContainerValue;
use Componenta\Config\Exception\InvalidContainerValueException;
use Componenta\Config\ConfigKey;
use Componenta\Config\Environment;
use Componenta\CQRS\Command\Middleware\OperationHandlerInterface;
use Componenta\CQRS\Command\Operation;
use Componenta\CQRS\Command\OperationInterface;
use Componenta\CQRS\Command\OperationResult;
use Componenta\DI\ContainerFactory;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;
use Componenta\CQRS\Command\Exception\RetryableExceptionInterface;
use Componenta\CQRS\Retry\Attribute\Retry;
use Componenta\CQRS\Retry\ConfigProvider;

#[Retry(maxAttempts: 2, backoff: new FixedBackoff(0))]
final class RetryProviderCommand
{
}
#[Retry(maxAttempts: 2, backoff: new FixedBackoff(0), when: static function (Throwable $failure, OperationInterface $operation, int $attempt): bool {
    ++$operation->command->decisions;

    return $failure instanceof RetryProviderFailure && $attempt === 1;
})]
final class RetryProviderCallbackCommand
{
    public int $decisions = 0;
}
final class RetryProviderFailure extends RuntimeException implements RetryableExceptionInterface
{
}

it('uses reflection metadata through real provider wiring without a map', function (object $command): void {
    $composition = (new ConfigFactory())->create(new Environment([]), new \Componenta\CQRS\ConfigProvider(), new ConfigProvider());
    $container = (new ContainerFactory())->create($composition->config, $composition->dependencies);
    $handler = new class () implements OperationHandlerInterface {
        public int $calls = 0;
        public function handle(OperationInterface $operation): OperationInterface
        {
            if (++$this->calls === 1) {
                throw new RetryProviderFailure();
            }
            return $operation->withResult(new OperationResult('retried'));
        }
    };
    $result = $container->service(RetryMiddleware::class)->execute(Operation::create($command), $handler);
    expect($result->result?->value)->toBe('retried')->and($handler->calls)->toBe(2);
    if ($command instanceof RetryProviderCallbackCommand) {
        expect($command->decisions)->toBe(1);
    }
})->with(['default' => [new RetryProviderCommand()], 'condition' => [new RetryProviderCallbackCommand()]]);


it('registers the retry factory and rejects a non-metadata service explicitly', function (): void {
    $factoryClass = \Componenta\CQRS\Command\Factory\RetryMiddlewareFactory::class;
    $config = (new ConfigProvider())();
    expect($config[ConfigKey::DEPENDENCIES][ConfigKey::FACTORIES][RetryMiddleware::class])->toBe($factoryClass);
    $settings = new Config([], new Environment([]));
    $container = $this->createMock(\Psr\Container\ContainerInterface::class);
    $container->expects($this->once())->method('get')
        ->with(\Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface::class)
        ->willReturn(new stdClass());
    expect(fn () => (new $factoryClass())(new ContainerValue($container, $settings)))
        ->toThrow(InvalidContainerValueException::class, \Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface::class);
});
