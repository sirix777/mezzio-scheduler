<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use Sirix\Mezzio\Scheduler\Command\ListCommand;
use Sirix\Mezzio\Scheduler\Command\ListCommandFactory;
use Sirix\Mezzio\Scheduler\Command\RunCommand;
use Sirix\Mezzio\Scheduler\Command\RunCommandFactory;
use Sirix\Mezzio\Scheduler\Command\WorkCommand;
use Sirix\Mezzio\Scheduler\Command\WorkCommandFactory;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorageFactory;
use Sirix\Mezzio\Scheduler\Storage\RedisStorage;
use Sirix\Mezzio\Scheduler\Storage\RedisStorageFactory;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;

final class ConfigProvider
{
    /**
     * @return array<string, mixed>
     */
    public function __invoke(): array
    {
        return [
            'dependencies' => [
                'aliases'   => [
                    StorageInterface::class => FilesystemStorage::class,
                ],
                'factories' => [
                    FilesystemStorage::class => FilesystemStorageFactory::class,
                    RedisStorage::class      => RedisStorageFactory::class,
                    SchedulerConfig::class   => SchedulerConfigFactory::class,
                    SchedulerFactory::class  => SchedulerFactoryFactory::class,
                    RunCommand::class        => RunCommandFactory::class,
                    ListCommand::class       => ListCommandFactory::class,
                    WorkCommand::class       => WorkCommandFactory::class,
                ],
            ],
            'laminas-cli'  => [
                'commands' => [
                    'schedule:run'  => RunCommand::class,
                    'schedule:list' => ListCommand::class,
                    'schedule:work' => WorkCommand::class,
                ],
            ],
        ];
    }
}
