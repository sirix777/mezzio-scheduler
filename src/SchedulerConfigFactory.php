<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use Psr\Container\ContainerInterface;
use Sirix\ContainerResolver\ContainerResolver;

/**
 * @internal
 */
final class SchedulerConfigFactory
{
    public function __invoke(ContainerInterface $container): SchedulerConfig
    {
        return new SchedulerConfig(ContainerResolver::forFactory($container, self::class)->optionalMap());
    }
}
