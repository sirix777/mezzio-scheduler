<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use Laminas\ServiceManager\ServiceManager;
use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\SchedulerConfigFactory;

final class SchedulerConfigFactoryTest extends TestCase
{
    public function testItBuildsTheConfigFromTheApplicationConfig(): void
    {
        $container = new ServiceManager();
        $container->setService('config', [
            'scheduler' => [
                'state_dir' => 'var/state',
            ],
        ]);

        self::assertSame('var/state', (new SchedulerConfigFactory())($container)->stateDir());
    }

    public function testItAcceptsAMissingApplicationConfig(): void
    {
        self::assertSame('data/scheduler', (new SchedulerConfigFactory())(new ServiceManager())->stateDir());
    }

    public function testItDoesNotValidateTheConfig(): void
    {
        $container = new ServiceManager();
        $container->setService('config', [
            'scheduler' => [
                'tasks' => 'x',
            ],
        ]);

        (new SchedulerConfigFactory())($container);

        $this->expectNotToPerformAssertions();
    }
}
