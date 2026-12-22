<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use Psr\Container\ContainerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
use Symfony\Component\Clock\Clock;

/**
 * @internal
 */
final class ListCommandFactory
{
    public function __invoke(ContainerInterface $container): ListCommand
    {
        $resolver = ContainerResolver::forFactory($container, self::class);

        return new ListCommand(
            $resolver->getAs(SchedulerConfig::class, SchedulerConfig::class),
            new Clock(),
            static fn (): StorageInterface => $resolver->getAs(StorageInterface::class, StorageInterface::class),
        );
    }
}
