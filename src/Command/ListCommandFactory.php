<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use Psr\Container\ContainerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Symfony\Component\Clock\Clock;

/**
 * @internal
 */
final class ListCommandFactory
{
    public function __invoke(ContainerInterface $container): ListCommand
    {
        return new ListCommand(
            ContainerResolver::forFactory($container, self::class)->getAs(SchedulerConfig::class, SchedulerConfig::class),
            new Clock(),
        );
    }
}
