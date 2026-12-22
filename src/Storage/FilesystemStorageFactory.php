<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Storage;

use Psr\Container\ContainerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Sirix\Mezzio\Scheduler\SchedulerConfig;

/**
 * @internal
 */
final class FilesystemStorageFactory
{
    public function __invoke(ContainerInterface $container): FilesystemStorage
    {
        return new FilesystemStorage(
            ContainerResolver::forFactory($container, self::class)->getAs(SchedulerConfig::class, SchedulerConfig::class),
        );
    }
}
