<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Storage;

use Psr\Container\ContainerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Sirix\Mezzio\Scheduler\SchedulerConfig;

/**
 * @internal
 */
final class RedisStorageFactory
{
    public function __invoke(ContainerInterface $container): RedisStorage
    {
        $resolver = ContainerResolver::forFactory($container, self::class);

        return new RedisStorage(
            $resolver->getAs(SchedulerConfig::class, SchedulerConfig::class),
            $resolver->getExisting(...),
        );
    }
}
