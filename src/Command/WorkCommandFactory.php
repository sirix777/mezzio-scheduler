<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use Psr\Container\ContainerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Sirix\Mezzio\Scheduler\SchedulerFactory;

use function extension_loaded;

/**
 * @internal
 */
final class WorkCommandFactory
{
    public function __invoke(ContainerInterface $container): WorkCommand
    {
        return new WorkCommand(
            ContainerResolver::forFactory($container, self::class)->getAs(SchedulerFactory::class, SchedulerFactory::class),
            extension_loaded('pcntl'),
        );
    }
}
