<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use Laminas\ServiceManager\ServiceManager;
use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\Command\ListCommand;
use Sirix\Mezzio\Scheduler\Command\RunCommand;
use Sirix\Mezzio\Scheduler\Command\WorkCommand;
use Sirix\Mezzio\Scheduler\ConfigProvider;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use Sirix\Mezzio\Scheduler\Storage\RedisStorage;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;

final class ConfigProviderTest extends TestCase
{
    public function testEverythingResolvesEvenWithAnInvalidTask(): void
    {
        $config = (new ConfigProvider())();
        $config = [
            ...$config,
            'scheduler' => [
                'tasks' => [
                    'nope' => [
                        'every' => 0,
                    ],
                ],
            ],
        ];

        $container = new ServiceManager($config['dependencies']);
        $container->setService('config', $config);

        self::assertInstanceOf(SchedulerConfig::class, $container->get(SchedulerConfig::class));
        self::assertInstanceOf(SchedulerFactory::class, $container->get(SchedulerFactory::class));
        self::assertInstanceOf(RunCommand::class, $container->get(RunCommand::class));
        self::assertInstanceOf(ListCommand::class, $container->get(ListCommand::class));
        self::assertInstanceOf(WorkCommand::class, $container->get(WorkCommand::class));
    }

    public function testItRegistersTheCommands(): void
    {
        self::assertSame(
            [
                'schedule:run'  => RunCommand::class,
                'schedule:list' => ListCommand::class,
                'schedule:work' => WorkCommand::class,
            ],
            (new ConfigProvider())()['laminas-cli']['commands'],
        );
    }

    public function testTheStorageCanBeReplaced(): void
    {
        $config    = (new ConfigProvider())();
        $container = new ServiceManager($config['dependencies']);
        $container->setService('config', $config);
        self::assertInstanceOf(FilesystemStorage::class, $container->get(StorageInterface::class));

        self::assertInstanceOf(RedisStorage::class, $container->get(RedisStorage::class));

        $custom                                                     = $this->createStub(StorageInterface::class);
        $config['dependencies']['aliases'][StorageInterface::class] = 'custom';
        $config['dependencies']['services']['custom']               = $custom;

        self::assertSame($custom, (new ServiceManager($config['dependencies']))->get(StorageInterface::class));
    }
}
