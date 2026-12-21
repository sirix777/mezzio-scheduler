<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use Psr\Container\ContainerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Sirix\Mezzio\Scheduler\SchedulerFactory;

/**
 * @internal
 */
final class RunCommandFactory
{
    public function __invoke(ContainerInterface $container): RunCommand
    {
        return new RunCommand(
            ContainerResolver::forFactory($container, self::class)->getAs(SchedulerFactory::class, SchedulerFactory::class),
        );
    }
}
