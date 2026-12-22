<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\Attribute\Scheduled;
use Sirix\Mezzio\Scheduler\Command\RunCommand;
use Sirix\Mezzio\Scheduler\Command\WorkCommand;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\Task;
use SirixTest\Mezzio\Scheduler\TestAsset\BothFieldsCommand;
use SirixTest\Mezzio\Scheduler\TestAsset\ChildCommand;
use SirixTest\Mezzio\Scheduler\TestAsset\CronCommand;
use SirixTest\Mezzio\Scheduler\TestAsset\PlainCommand;
use Symfony\Component\Cache\Adapter\PdoAdapter;

use function date_default_timezone_get;

final class SchedulerConfigTest extends TestCase
{
    /**
     * @param array<string, string> $commands
     * @param array<string, mixed>  $tasks
     * @param list<Task>            $expected
     */
    #[DataProvider('provideTasks')]
    public function testItResolvesTasks(array $commands, array $tasks, array $expected): void
    {
        $config = new SchedulerConfig(self::config($commands, [
            'tasks' => $tasks,
        ]));

        self::assertEquals($expected, $config->tasks());
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>, list<Task>}>
     */
    public static function provideTasks(): iterable
    {
        yield 'attribute' => [
            [
                'c' => CronCommand::class,
            ],
            [],
            [new Task('c', '0 3 * * *', null, ['--a'], 'attribute')],
        ];

        yield 'not inherited' => [[
            'c' => ChildCommand::class,
        ], [], []];

        yield 'no attribute' => [[
            'p' => PlainCommand::class,
        ], [], []];

        yield 'config only' => [
            [
                'p' => PlainCommand::class,
            ],
            [
                'p' => [
                    'every' => 60,
                ],
            ],
            [new Task('p', null, 60, [], 'config')],
        ];

        yield 'service id is not a class' => [
            [
                'x' => 'some.service',
            ],
            [
                'x' => [
                    'every' => 60,
                ],
            ],
            [new Task('x', null, 60, [], 'config')],
        ];

        yield 'interval replaces cron' => [
            [
                'c' => CronCommand::class,
            ],
            [
                'c' => [
                    'every' => 60,
                ],
            ],
            [new Task('c', null, 60, ['--a'], 'attribute')],
        ];

        yield 'cron replaces interval' => [
            [
                'b' => BothFieldsCommand::class,
            ],
            [
                'b' => [
                    'cron' => '* * * * *',
                ],
            ],
            [new Task('b', '* * * * *', null, [], 'attribute')],
        ];

        yield 'arguments replaced' => [
            [
                'c' => CronCommand::class,
            ],
            [
                'c' => [
                    'arguments' => ['--b'],
                ],
            ],
            [new Task('c', '0 3 * * *', null, ['--b'], 'attribute')],
        ];

        yield 'disabled' => [[
            'c' => CronCommand::class,
        ], [
            'c' => false,
        ], []];

        yield 'nothing configured' => [[], [], []];
    }

    public function testItWorksWithoutAnyConfiguration(): void
    {
        $config = new SchedulerConfig([]);

        self::assertSame([], $config->tasks());
        self::assertSame('data/scheduler', $config->stateDir());
        self::assertSame(date_default_timezone_get(), $config->timezone()->getName());
    }

    public function testItReadsTheStateDirAndTheTimeZone(): void
    {
        $config = new SchedulerConfig(self::config([], [
            'state_dir' => 'var/s',
            'timezone'  => 'Europe/Berlin',
        ]));

        self::assertSame('var/s', $config->stateDir());
        self::assertEquals(new DateTimeZone('Europe/Berlin'), $config->timezone());
    }

    /**
     * @param array<string, string> $commands
     * @param array<string, mixed>  $scheduler
     */
    #[DataProvider('provideInvalidTasks')]
    public function testItRejectsInvalidTasks(array $commands, array $scheduler, string $name): void
    {
        $config = new SchedulerConfig(self::config($commands, $scheduler));

        $this->expectException(SchedulerException::class);
        $this->expectExceptionMessage('"' . $name . '"');

        $config->tasks();
    }

    /**
     * @return iterable<string, array{array<string, string>, array<string, mixed>, string}>
     */
    public static function provideInvalidTasks(): iterable
    {
        $plain = [
            'p' => PlainCommand::class,
        ];

        yield 'unknown command' => [
            $plain, [
                'tasks' => [
                    'nope' => [
                        'every' => 60,
                    ],
                ],
            ], 'nope'];

        yield 'entry true' => [
            $plain, [
                'tasks' => [
                    'p' => true,
                ],
            ], 'p'];

        yield 'entry null' => [
            $plain, [
                'tasks' => [
                    'p' => null,
                ],
            ], 'p'];

        yield 'entry null over an attribute' => [[
            'c' => CronCommand::class,
        ], [
            'tasks' => [
                'c' => null,
            ],
        ], 'c'];

        yield 'both cron and every' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'cron'  => '* * * * *',
                        'every' => 60,
                    ],
                ],
            ], 'p'];

        yield 'neither' => [
            $plain, [
                'tasks' => [
                    'p' => [],
                ],
            ], 'p'];

        yield 'bad cron' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'cron' => 'bad x',
                    ],
                ],
            ], 'p'];

        yield 'impossible date' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'cron' => '0 0 30 2 *',
                    ],
                ],
            ], 'p'];

        yield 'hashed cron' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'cron' => '#daily',
                    ],
                ],
            ], 'p'];

        yield 'cron not a string' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'cron' => 5,
                    ],
                ],
            ], 'p'];

        yield 'zero interval' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'every' => 0,
                    ],
                ],
            ], 'p'];

        yield 'interval not an int' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'every' => '60',
                    ],
                ],
            ], 'p'];

        yield 'arguments not a list' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'every'     => 60,
                        'arguments' => 'x',
                    ],
                ],
            ], 'p'];

        yield 'argument not a string' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'every'     => 60,
                        'arguments' => [1],
                    ],
                ],
            ], 'p'];

        yield 'arguments with keys' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'every'     => 60,
                        'arguments' => [
                            'k' => 'v',
                        ],
                    ],
                ],
            ], 'p'];

        yield 'unknown key' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'evry' => 60,
                    ],
                ],
            ], 'p'];

        foreach ([RunCommand::class, WorkCommand::class] as $command) {
            yield 'own command ' . $command => [[
                'alias' => $command,
            ], [
                'tasks' => [
                    'alias' => [
                        'every' => 60,
                    ],
                ],
            ], 'alias'];
        }

        yield 'arguments null' => [
            $plain, [
                'tasks' => [
                    'p' => [
                        'every'     => 60,
                        'arguments' => null,
                    ],
                ],
            ], 'p'];

        yield 'attribute with both fields' => [[
            'b' => BothFieldsCommand::class,
        ], [], 'b'];

        yield 'attribute with a wrong type' => [[
            'w' => (new #[Scheduled(every: '60')] class {})::class, // @phpstan-ignore argument.type
        ], [], 'w'];

        yield 'attribute with an unknown argument' => [[
            'u' => (new #[Scheduled(evry: 60)] class {})::class, // @phpstan-ignore argument.unknown
        ], [], 'u'];

        yield 'repeated attribute' => [[
            'r' => (new #[Scheduled(every: 60)] #[Scheduled(every: 90)] class {})::class, // @phpstan-ignore attribute.nonRepeatable
        ], [], 'r'];
    }

    public function testTheFirstErrorWins(): void
    {
        $config = new SchedulerConfig(self::config(
            [
                'a' => PlainCommand::class,
                'b' => PlainCommand::class,
            ],
            [
                'tasks' => [
                    'a' => [
                        'every' => 0,
                    ],
                    'b' => [
                        'every' => -1,
                    ],
                ],
            ],
        ));

        $this->expectException(SchedulerException::class);
        $this->expectExceptionMessage('"a"');

        $config->tasks();
    }

    /**
     * @param array<string, mixed> $scheduler
     */
    #[DataProvider('provideInvalidSections')]
    public function testItRejectsAnInvalidSchedulerSection(array $scheduler, string $method): void
    {
        $config = new SchedulerConfig(self::config([], $scheduler));

        $this->expectException(SchedulerException::class);

        $config->{$method}();
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function provideInvalidSections(): iterable
    {
        yield 'unknown time zone' => [[
            'timezone' => 'Mars/Base',
        ], 'timezone'];

        yield 'time zone not a string' => [[
            'timezone' => 5,
        ], 'timezone'];

        yield 'empty state dir' => [[
            'state_dir' => '',
        ], 'stateDir'];

        yield 'tasks not a map' => [[
            'tasks' => 'x',
        ], 'tasks'];

        yield 'tasks null' => [[
            'tasks' => null,
        ], 'tasks'];

        yield 'state dir null' => [[
            'state_dir' => null,
        ], 'stateDir'];

        yield 'time zone null' => [[
            'timezone' => null,
        ], 'timezone'];

        yield 'unknown key' => [[
            'task' => [],
        ], 'tasks'];

        yield 'unknown key for time zone' => [[
            'task' => [],
        ], 'timezone'];
    }

    #[TestWith(['x'])]
    #[TestWith([null])]
    public function testItRejectsASchedulerSectionThatIsNotAnArray(mixed $section): void
    {
        $this->expectException(SchedulerException::class);

        (new SchedulerConfig([
            'scheduler' => $section,
        ]))->tasks();
    }

    public function testThePrefixIsEmptyByDefault(): void
    {
        $config = new SchedulerConfig([]);

        self::assertSame('', $config->prefix());
        self::assertNull($config->storageClient());
        self::assertSame('schedule', $config->prefixed('schedule'));
        self::assertSame('scheduler', $config->cacheNamespace());
    }

    public function testItPrefixesNames(): void
    {
        $config = new SchedulerConfig([
            'scheduler' => [
                'prefix'         => 'app',
                'storage_client' => 'redis',
            ],
        ]);

        self::assertSame('app:task.a:b', $config->prefixed('task.a:b'));
        self::assertSame('app.scheduler', $config->cacheNamespace());
        self::assertSame('redis', $config->storageClient());
    }

    public function testLockNamesOfDifferentPrefixesNeverMeet(): void
    {
        $prefixed = static fn (string $prefix): SchedulerConfig => new SchedulerConfig([
            'scheduler' => [
                'prefix' => $prefix,
            ],
        ]);

        self::assertNotSame($prefixed('shop')->prefixed('task.eu.schedule'), $prefixed('shop.task.eu')->prefixed('schedule'));
    }

    public function testDatabaseCachesAcceptEveryAllowedPrefix(): void
    {
        $config = new SchedulerConfig([
            'scheduler' => [
                'prefix' => 'aZ09.-',
            ],
        ]);

        // They allow fewer characters than the other caches and check them when constructed, before connecting.
        self::assertNotEmpty([new PdoAdapter('sqlite::memory:', $config->cacheNamespace())]);
    }

    public function testItRejectsAnInvalidPrefix(): void
    {
        foreach (['app:prod', 'my_app', 'a b', "app\n", 5, null] as $prefix) {
            try {
                (new SchedulerConfig([
                    'scheduler' => [
                        'prefix' => $prefix,
                    ],
                ]))->prefix();
                self::fail('Expected an exception.');
            } catch (SchedulerException $exception) {
                self::assertStringContainsString('scheduler.prefix', $exception->getMessage());
            }
        }
    }

    public function testItRejectsAnInvalidStorageClient(): void
    {
        foreach (['', 5] as $client) {
            try {
                (new SchedulerConfig([
                    'scheduler' => [
                        'storage_client' => $client,
                    ],
                ]))->storageClient();
                self::fail('Expected an exception.');
            } catch (SchedulerException $exception) {
                self::assertStringContainsString('scheduler.storage_client', $exception->getMessage());
            }
        }
    }

    /**
     * @param array<string, string> $commands
     * @param array<string, mixed>  $scheduler
     *
     * @return array<string, mixed>
     */
    private static function config(array $commands, array $scheduler = []): array
    {
        return [
            'laminas-cli' => [
                'commands' => $commands,
            ],
            'scheduler'   => $scheduler,
        ];
    }
}
