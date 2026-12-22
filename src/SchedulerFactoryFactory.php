<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use const PHP_BINARY;

use DateTimeZone;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Sirix\ContainerResolver\ContainerResolver;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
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
            // The checkpoint starts from this clock, and Symfony 7.4.21 misreads it in the hour that clocks repeat.
            new Clock(timezone: new DateTimeZone('UTC')),
            // The running script as PHP resolved it: absolute, and valid after laminas-cli changes the directory,
            // unlike a relative $_SERVER['argv'][0].
            [PHP_BINARY, get_included_files()[0]],
            static fn (): StorageInterface => $resolver->getAs(StorageInterface::class, StorageInterface::class),
        );
    }
}
