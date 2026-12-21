<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use const PHP_BINARY;

use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Symfony\Component\Clock\Clock;

use function get_included_files;

/**
 * @internal
 */
final class SchedulerFactoryFactory
{
    public function __invoke(ContainerInterface $container): SchedulerFactory
    {
        $resolver = ContainerResolver::forFactory($container, self::class);

        return new SchedulerFactory(
            $resolver->getAs(SchedulerConfig::class, SchedulerConfig::class),
            $resolver->optionalAs(LoggerInterface::class, LoggerInterface::class),
            new Clock(),
            // The running script as PHP resolved it: absolute, and valid after laminas-cli changes the directory,
            // unlike a relative $_SERVER['argv'][0].
            [PHP_BINARY, get_included_files()[0]],
        );
    }
}
