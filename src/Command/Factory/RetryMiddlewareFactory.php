<?php

declare(strict_types=1);

namespace Componenta\CQRS\Command\Factory;

use Componenta\Config\ContainerValue;
use Componenta\CQRS\Command\Metadata\CommandMetadataProviderInterface;
use Componenta\CQRS\Command\Middleware\RetryMiddleware;

final class RetryMiddlewareFactory
{
    public function __invoke(ContainerValue $container): RetryMiddleware
    {
        return new RetryMiddleware($container->service(CommandMetadataProviderInterface::class));
    }
}
