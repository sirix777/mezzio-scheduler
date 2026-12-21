<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use const PHP_BINARY;

use Laminas\ServiceManager\ServiceManager;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionProperty;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Sirix\Mezzio\Scheduler\SchedulerFactoryFactory;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\NativeClock;

use function get_included_files;
use function is_file;

final class SchedulerFactoryFactoryTest extends TestCase
{
    public function testItBuildsTheFactoryWithoutALogger(): void
    {
        $factory = $this->build(null);

        self::assertNull($this->property($factory, 'logger'));
        self::assertInstanceOf(Clock::class, $this->property($factory, 'clock'));
        self::assertSame(
            [PHP_BINARY, get_included_files()[0]],
            $this->property($factory, 'consoleCommand'),
        );
    }

    public function testItsClockIgnoresTheTimezoneOfPhp(): void
    {
        // Symfony's global clock keeps the time zone PHP had when it was first used.
        $clock = Clock::get();
        Clock::set(new NativeClock('Europe/Riga'));

        try {
            self::assertSame('UTC', $this->property($this->build(null), 'clock')->now()->getTimezone()->getName());
        } finally {
            Clock::set($clock);
        }
    }

    public function testItUsesTheLoggerOfTheContainer(): void
    {
        $logger = new NullLogger();

        self::assertSame($logger, $this->property($this->build($logger), 'logger'));
    }

    public function testItStartsChildrenFromAnyWorkingDirectory(): void
    {
        // laminas-cli changes the working directory, so a relative $_SERVER['argv'][0] would not resolve any more.
        $script = $this->property($this->build(null), 'consoleCommand')[1];

        self::assertStringStartsWith('/', $script);
        self::assertTrue(is_file($script));
    }

    private function build(?LoggerInterface $logger): SchedulerFactory
    {
        $container = new ServiceManager();
        $container->setService(SchedulerConfig::class, new SchedulerConfig([]));
        if ($logger instanceof LoggerInterface) {
            $container->setService(LoggerInterface::class, $logger);
        }

        return (new SchedulerFactoryFactory())($container);
    }

    private function property(SchedulerFactory $factory, string $name): mixed
    {
        return (new ReflectionProperty($factory, $name))->getValue($factory);
    }
}
