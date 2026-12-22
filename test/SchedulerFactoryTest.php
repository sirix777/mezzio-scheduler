<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use const GLOB_ONLYDIR;
use const PHP_BINARY;

use Closure;
use Exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\Scheduler;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
use SirixTest\Mezzio\Scheduler\TestAsset\FaultyCache;
use SirixTest\Mezzio\Scheduler\TestAsset\FaultyStorage;
use SirixTest\Mezzio\Scheduler\TestAsset\FaultyStore;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Lock\Store\InMemoryStore;

use function array_combine;
use function array_filter;
use function array_keys;
use function array_unique;
use function array_values;
use function chmod;
use function count;
use function file_put_contents;
use function glob;
use function mkdir;
use function posix_geteuid;
use function putenv;
use function str_contains;
use function str_ends_with;
use function unlink;

final class SchedulerFactoryTest extends TestCase
{
    use TemporaryDirectory;

    private string $dir;

    /** @var list<array{string, string}> */
    private array $logs = [];

    private MockClock $clock;

    private ?Closure $onStarted = null;

    protected function setUp(): void
    {
        $this->dir   = $this->temporaryPath('scheduler-state');
        $this->clock = new MockClock('2026-12-21 10:00:01', 'UTC');
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '-marker');
        $this->removeTree($this->dir);
    }

    public function testItRunsNothingOnTheFirstCall(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);

        self::assertSame(0, $this->call($factory));
    }

    public function testItRunsOncePerDueTime(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:01:01');
        self::assertSame(1, $this->call($factory));

        $this->clock->modify('10:01:30');
        self::assertSame(0, $this->call($factory));
    }

    public function testItRunsOnceAfterSeveralMissedRuns(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:09:01');
        self::assertSame(1, $this->call($factory));
    }

    public function testItDoesNotReplayMissedRunsInTheNextCalls(): void
    {
        $this->clock->modify('00:30:01');
        $factory = $this->factory([
            'hourly'   => [
                'cron'      => '0 * * * *',
                'arguments' => ['ok'],
            ],
            'quarter'  => [
                'cron'      => '15 * * * *',
                'arguments' => ['ok'],
            ],
            'interval' => [
                'every'     => 1800,
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $started = [];
        foreach (['05:20:01', '05:21:01', '05:22:01', '05:23:01', '05:24:01'] as $time) {
            $this->clock->modify($time);
            $started[] = $this->call($factory);
        }

        self::assertSame([3, 0, 0, 0, 0], $started);
    }

    /**
     * @param list<int> $expected starts in the stopped call and in the two calls after it
     */
    #[DataProvider('provideStops')]
    public function testItLeavesTheRestForTheNextSchedulerWhenStopped(
        string $before,
        string $due,
        string $timezone,
        int $allowed,
        array $expected
    ): void {
        $this->clock->modify($before);
        $task = [
            'cron'      => '30 * * * *',
            'arguments' => ['ok'],
        ];
        $factory = $this->factory([
            'a' => $task,
            'b' => $task,
            'c' => $task,
        ], $timezone);
        $this->call($factory);
        $this->clock->modify($due);

        $scheduler = $factory->create(new BufferedOutput());
        $scheduler->startDue(fn (): bool => $this->started() >= $allowed);
        $scheduler->release();
        $scheduler->wait();

        self::assertSame($expected, [$this->started(), $this->call($factory), $this->call($factory)]);
    }

    /**
     * @return iterable<string, array{string, string, string, int, list<int>}>
     */
    public static function provideStops(): iterable
    {
        yield 'before the first task' => ['10:00:01', '10:30:01', 'UTC', 0, [0, 3, 0]];

        yield 'after the first task' => ['10:00:01', '10:30:01', 'UTC', 1, [1, 2, 0]];

        yield 'after the last task' => ['10:00:01', '10:30:01', 'UTC', 3, [3, 0, 0]];

        yield 'after missed runs' => ['10:00:01', '15:40:01', 'UTC', 1, [1, 2, 0]];

        yield 'in the hour that clocks repeat' => ['2026-10-25 01:00:01', '2026-10-25 01:30:01', 'Europe/Berlin', 1, [1, 2, 0]];
    }

    public function testItRunsIntervals(): void
    {
        $factory = $this->factory([
            't' => [
                'every'     => 3600,
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:59:01');
        self::assertSame(0, $this->call($factory));

        $this->clock->modify('11:00:01');
        self::assertSame(1, $this->call($factory));

        $this->clock->modify('11:01:01');
        self::assertSame(0, $this->call($factory));
    }

    public function testItUsesTheConfiguredTimezone(): void
    {
        $this->clock->modify('00:58:01');
        $factory = $this->factory([
            't' => [
                'cron'      => '0 3 * * *',
                'arguments' => ['ok'],
            ],
        ], 'Europe/Riga');
        $this->call($factory);

        $this->clock->modify('01:00:01');
        self::assertSame(1, $this->call($factory));
    }

    public function testItKeepsRunningWhenClocksGoBack(): void
    {
        // 03:00 summer time in Riga; the hour from 03:00 to 04:00 comes twice.
        $this->clock->modify('2026-10-25 00:00:01');
        $factory = $this->factory([
            't' => [
                'cron'      => '*/10 * * * *',
                'arguments' => ['ok'],
            ],
        ], 'Europe/Riga');
        $this->call($factory);

        foreach (['00:10:01', '00:20:01', '01:00:01', '01:10:01'] as $time) {
            $this->clock->modify($time);
            self::assertSame(1, $this->call($factory), $time);
        }
    }

    public function testItStartsARunOnceWithTwoSchedulers(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);
        $this->clock->modify('10:01:01');

        $first  = $factory->create(new BufferedOutput());
        $second = $factory->create(new BufferedOutput());
        // The second scheduler works while the first is between starting the task and saving its checkpoint.
        $this->onStarted = static fn () => $second->startDue();
        $first->startDue();
        $this->onStarted = null;
        $first->wait();
        $second->wait();

        self::assertSame(1, $this->started());
        self::assertSame(0, $this->skipped());

        $first->release();
        $second->startDue();
        $second->wait();
        self::assertSame(1, $this->started());
        self::assertSame(0, $this->skipped());
    }

    public function testItDoesNotBlockTheNextCallWhileATaskRuns(): void
    {
        $marker  = $this->dir . '-marker';
        $factory = $this->factory([
            's' => [
                'cron'      => '* * * * *',
                'arguments' => ['sleep', $marker],
            ],
            'o' => [
                'cron'      => '*/2 * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:01:01');
        $first = $factory->create(new BufferedOutput());
        $first->startDue();
        $first->release();
        self::assertSame(1, $this->started());

        $this->clock->modify('10:02:01');
        $second = $factory->create(new BufferedOutput());
        $second->startDue();
        $second->release();
        $second->wait();
        $first->wait();

        self::assertSame(2, $this->started());
    }

    public function testItDoesNotRepeatARunWhenATaskIsAddedBeforeIt(): void
    {
        $task = [
            'cron'      => '0 3 * * *',
            'arguments' => ['ok'],
        ];
        $this->clock->modify('02:59:01');
        $this->call($this->factory([
            't' => $task,
        ]));
        $this->clock->modify('03:00:01');
        self::assertSame(1, $this->call($this->factory([
            't' => $task,
        ])));

        $this->clock->modify('03:05:01');
        self::assertSame(0, $this->call($this->factory([
            'new' => [
                'cron'      => '0 5 * * *',
                'arguments' => ['ok'],
            ],
            't'   => $task,
        ])));
    }

    public function testItWarnsOnceWhileAnotherSchedulerHoldsTheLock(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $first  = $factory->create(new BufferedOutput());
        $second = $factory->create(new BufferedOutput());
        $first->startDue();
        $first->startDue();
        self::assertSame(0, $this->warnings());

        $this->clock->modify('10:01:01');
        $second->startDue();
        $second->startDue();
        $second->startDue();
        self::assertSame(1, $this->warnings());
        self::assertSame(0, $this->started());

        $first->release();
        $second->startDue();
        $second->wait();
        self::assertSame(1, $this->started());
        self::assertSame(1, $this->warnings());
    }

    public function testItDoesNotHoldTheLockWithoutTasks(): void
    {
        $idle = $this->factory([])->create(new BufferedOutput());
        $idle->startDue();
        $idle->startDue();

        $this->clock->modify('10:01:01');
        self::assertSame(1, $this->call($this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ])));
    }

    public function testItKeepsRunningInOneInstance(): void
    {
        $factory   = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $scheduler = $factory->create(new BufferedOutput());
        $scheduler->startDue();

        foreach (['10:01:01', '10:02:01', '10:03:01'] as $time) {
            $this->clock->modify($time);
            $scheduler->startDue();
            $scheduler->wait();
        }
        self::assertSame(3, $this->started());
    }

    public function testItFailsWhenTheStateDirectoryIsUnusable(): void
    {
        file_put_contents($this->dir, 'x');
        $factory = $this->factory([]);

        try {
            $factory->create(new BufferedOutput());
            self::fail('Expected an exception.');
        } catch (SchedulerException $exception) {
            self::assertStringContainsString($this->dir, $exception->getMessage());
        }
    }

    public function testItFailsWhenTheStateDirectoryIsNotWritable(): void
    {
        $this->skipAsRoot();
        mkdir($this->dir, 0o555);
        $factory = $this->factory([]);

        $this->expectException(SchedulerException::class);
        $this->expectExceptionMessage($this->dir);
        $factory->create(new BufferedOutput());
    }

    public function testItFailsWhenTheStateCannotBeSaved(): void
    {
        $this->skipAsRoot();
        mkdir($this->dir);
        mkdir($this->dir . '/scheduler', 0o555);
        $factory   = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $scheduler = $factory->create(new BufferedOutput());

        try {
            $scheduler->startDue();
            self::fail('Expected an exception.');
        } catch (SchedulerException $exception) {
            self::assertStringContainsString($this->dir, $exception->getMessage());
        } finally {
            chmod($this->dir . '/scheduler', 0o755);
        }

        self::assertSame(0, $this->started());
    }

    public function testItFailsWhenTheStateBecomesUnwritable(): void
    {
        $this->skipAsRoot();
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);
        $this->clock->modify('10:01:01');
        $started = $this->started();
        $this->chmodTree(0o555);

        try {
            $this->expectException(SchedulerException::class);
            $this->call($factory);
        } finally {
            $this->chmodTree(0o755);
            self::assertSame($started, $this->started());
        }
    }

    public function testItFailsWhenTheCheckpointLockCannotBeOpened(): void
    {
        $this->skipAsRoot();
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $scheduler = $factory->create(new BufferedOutput());
        chmod($this->dir, 0o555);

        try {
            $this->expectException(SchedulerException::class);
            $scheduler->startDue();
        } finally {
            chmod($this->dir, 0o755);
        }
    }

    public function testItValidatesTheConfigBeforeTouchingTheDisk(): void
    {
        $factory = $this->factory([], 'Mars/Base');

        try {
            $factory->create(new BufferedOutput());
            self::fail('Expected an exception.');
        } catch (SchedulerException) {
            self::assertDirectoryDoesNotExist($this->dir);
        }
    }

    public function testItRefusesToRunInsideAScheduledTask(): void
    {
        putenv('SIRIX_SCHEDULER_TASK=outer');

        try {
            $this->expectException(SchedulerException::class);
            $this->expectExceptionMessage('"outer"');
            $this->factory([])->create(new BufferedOutput());
        } finally {
            putenv('SIRIX_SCHEDULER_TASK');
        }
    }

    public function testItFallsBackToTheConsoleLogger(): void
    {
        $output  = new BufferedOutput();
        $config  = new SchedulerConfig([
            'scheduler'   => [
                'state_dir' => $this->dir,
                'tasks'     => [
                    't' => [
                        'cron'      => '* * * * *',
                        'arguments' => ['fail'],
                    ],
                ],
            ],
            'laminas-cli' => [
                'commands' => [
                    't' => 't',
                ],
            ],
        ]);
        $factory = new SchedulerFactory(
            $config,
            null,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/Fixture/console.php'],
            static fn (): FilesystemStorage => new FilesystemStorage($config),
        );
        $factory->create($output)->startDue();
        $this->clock->modify('10:01:01');
        $scheduler = $factory->create($output);
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        self::assertTrue($scheduler->hasFailures());
        self::assertStringContainsString('Scheduled task t failed', $output->fetch());
    }

    public function testItKeepsTheLockNamesOfTheFirstRelease(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);
        $locks = new LockFactory(new FlockStore($this->dir));

        $task = $locks->createLock('task.t');
        self::assertTrue($task->acquire());
        $this->clock->modify('10:01:01');
        self::assertSame(0, $this->call($factory));
        self::assertSame(1, $this->skipped());
        $task->release();

        $schedule = $locks->createLock('schedule');
        self::assertTrue($schedule->acquire());
        $this->clock->modify('10:02:01');
        self::assertSame(0, $this->call($factory));
    }

    public function testItPrefixesTheLockNames(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ], prefix: 'app');
        $this->call($factory);
        $locks = new LockFactory(new FlockStore($this->dir));

        $other = $locks->createLock('task.t');
        self::assertTrue($other->acquire());
        $this->clock->modify('10:01:01');
        self::assertSame(1, $this->call($factory));

        $own = $locks->createLock('app:task.t');
        self::assertTrue($own->acquire());
        $this->clock->modify('10:02:01');
        self::assertSame(0, $this->call($factory));
    }

    #[DataProvider('provideCacheNamespaces')]
    public function testItNamesTheCacheOfAnyStorage(string $prefix, string $expected): void
    {
        $storage = new class implements StorageInterface {
            public string $namespace = '';

            public function lockStore(): InMemoryStore
            {
                return new InMemoryStore();
            }

            public function cache(string $namespace): ArrayAdapter
            {
                $this->namespace = $namespace;

                return new ArrayAdapter();
            }
        };
        $config = new SchedulerConfig([
            'scheduler' => [
                'prefix' => $prefix,
            ],
        ]);
        (new SchedulerFactory($config, null, $this->clock, [PHP_BINARY], static fn (): StorageInterface => $storage))->create(new BufferedOutput());

        self::assertSame($expected, $storage->namespace);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideCacheNamespaces(): iterable
    {
        yield 'no prefix' => ['', 'scheduler'];

        yield 'prefix' => ['app', 'app.scheduler'];
    }

    public function testItDoesNotBuildTheStorageForAnInvalidConfig(): void
    {
        $factory = new SchedulerFactory(
            new SchedulerConfig([
                'scheduler' => [
                    'timezone' => 'Mars/Base',
                ],
            ]),
            null,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/Fixture/console.php'],
            static fn () => self::fail('The storage must not be built.'),
        );

        $this->expectException(SchedulerException::class);
        $factory->create(new BufferedOutput());
    }

    public function testItKeepsTheRunOfATaskThatCouldNotBeLocked(): void
    {
        $store = new FaultyStore($this->dir);
        $task  = [
            'cron'      => '* * * * *',
            'arguments' => ['ok'],
        ];
        $factory = $this->factory([
            'a' => $task,
            'b' => $task,
            'c' => $task,
        ], store: $store);
        $this->call($factory);
        $this->clock->modify('10:01:01');
        $store->saveFailure = static fn (Key $key): ?Exception => str_ends_with((string) $key, 'task.b') ? new Exception('store down') : null;

        $scheduler = $factory->create(new BufferedOutput());

        try {
            $scheduler->startDue();
            self::fail('Expected an exception.');
        } catch (SchedulerException) {
            self::assertSame(1, $this->started());
        } finally {
            $scheduler->release();
            $scheduler->wait();
        }

        $store->saveFailure = null;
        self::assertSame(2, $this->call($factory));
        self::assertSame(0, $this->call($factory));
    }

    /**
     * One write of the checkpoint takes two writes of the cache.
     */
    #[DataProvider('provideWritesLeft')]
    public function testItKeepsTheRunWhenTheCheckpointFailsAfterALockFailure(int $writesLeft): void
    {
        [$factory, $store, $cache] = $this->faultyFactory();
        $store->saveFailure        = static function(Key $key) use ($cache, $writesLeft): ?Exception {
            if (! str_ends_with((string) $key, 'task.b')) {
                return null;
            }

            $cache->writesLeft = $writesLeft;

            return new Exception('store down');
        };
        $scheduler = $factory->create(new BufferedOutput());

        try {
            $scheduler->startDue();
            self::fail('Expected an exception.');
        } catch (SchedulerException) {
        } finally {
            $scheduler->release();
            $scheduler->wait();
        }

        $store->saveFailure = null;
        $cache->writesLeft  = null;
        self::assertSame(2, $this->call($factory));
    }

    #[DataProvider('provideWritesLeft')]
    public function testItKeepsTheRunWhenTheCheckpointFailsWhileStopping(int $writesLeft): void
    {
        [$factory, , $cache] = $this->faultyFactory();
        $scheduler           = $factory->create(new BufferedOutput());

        try {
            $scheduler->startDue(function() use ($cache, $writesLeft): bool {
                if (1 !== $this->started()) {
                    return false;
                }

                $cache->writesLeft = $writesLeft;

                return true;
            });
        } finally {
            $scheduler->release();
            $scheduler->wait();
        }

        $cache->writesLeft = null;
        self::assertSame(2, $this->call($factory));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function provideWritesLeft(): iterable
    {
        yield 'every write fails' => [0];

        yield 'only the first write succeeds' => [2];
    }

    public function testItStoresTheCheckpointInUtcFromTheFirstWrite(): void
    {
        [$factory, $cache] = $this->stoppedInTheRepeatedHour();
        // The stop writes nothing again, so this is what the generator stored.
        $state = $cache->getItem('scheduler')->get();

        self::assertSame('UTC', $state[0]->getTimezone()->getName());
        self::assertSame('UTC', $state[2]->getTimezone()->getName());
        self::assertSame(2, $this->call($factory));
    }

    public function testItFailsWhenTheLastSaveAfterAFullPassFails(): void
    {
        [$factory, , $cache] = $this->faultyFactory();
        // After the third task one save of the generator is left, then the final one.
        $this->onStarted = function() use ($cache): void {
            if (3 === $this->started()) {
                $cache->writesLeft = 2;
            }
        };
        $scheduler = $factory->create(new BufferedOutput());

        try {
            $this->expectException(SchedulerException::class);
            $scheduler->startDue();
        } finally {
            $scheduler->release();
            $scheduler->wait();
        }
    }

    public function testTheCheckpointLockNeverOutlivesItsTtl(): void
    {
        $store   = new FaultyStore($this->dir);
        $factory = $this->factory([
            't' => [
                'cron'      => '0 3 * * *',
                'arguments' => ['ok'],
            ],
        ], store: $store);
        $scheduler = $factory->create(new BufferedOutput());
        $scheduler->startDue();
        $this->clock->modify('2026-12-22 03:00:01');
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        self::assertSame([300.0], array_values(array_unique($store->refreshes)));
    }

    /**
     * The first 02:30 of the day that Berlin repeats the hour, stopped after the first of three tasks, with a cache that
     * stores nothing more.
     *
     * @return array{SchedulerFactory, FaultyCache}
     */
    private function stoppedInTheRepeatedHour(): array
    {
        $this->clock->modify('2026-10-25 00:00:01');
        $cache = new FaultyCache('scheduler', 0, $this->dir);
        $task  = [
            'cron'      => '30 * * * *',
            'arguments' => ['ok'],
        ];
        $factory = $this->factory([
            'a' => $task,
            'b' => $task,
            'c' => $task,
        ], 'Europe/Berlin', store: new FaultyStore($this->dir), cache: $cache);
        $this->call($factory);
        $this->clock->modify('2026-10-25 00:30:01');
        $scheduler = $factory->create(new BufferedOutput());

        $scheduler->startDue(function() use ($cache): bool {
            if (1 !== $this->started()) {
                return false;
            }

            $cache->writesLeft = 0;

            return true;
        });
        $scheduler->release();
        $scheduler->wait();
        $cache->writesLeft = null;

        return [$factory, $cache];
    }

    /**
     * Three tasks that are due, after a first call that recorded the starting point.
     *
     * @return array{SchedulerFactory, FaultyStore, FaultyCache}
     */
    private function faultyFactory(): array
    {
        $store = new FaultyStore($this->dir);
        $cache = new FaultyCache('scheduler', 0, $this->dir);
        $task  = [
            'cron'      => '* * * * *',
            'arguments' => ['ok'],
        ];
        $factory = $this->factory([
            'a' => $task,
            'b' => $task,
            'c' => $task,
        ], store: $store, cache: $cache);
        $this->call($factory);
        $this->clock->modify('10:01:01');

        return [$factory, $store, $cache];
    }

    /**
     * @param array<string, array<string, mixed>> $tasks
     */
    private function factory(
        array $tasks,
        string $timezone = 'UTC',
        string $prefix = '',
        ?FaultyStore $store = null,
        ?FaultyCache $cache = null
    ): SchedulerFactory {
        $logger = new class($this->logs, $this->onStarted) extends AbstractLogger {
            /** @param list<array{string, string}> $logs */
            public function __construct(private array &$logs, private ?Closure &$onStarted) {}

            /** @param array<string, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message];
                if ($this->onStarted instanceof Closure && str_ends_with((string) $message, ' started')) {
                    ($this->onStarted)();
                }
            }
        };

        $config = new SchedulerConfig([
            'scheduler'   => [
                'state_dir' => $this->dir,
                'timezone'  => $timezone,
                'prefix'    => $prefix,
                'tasks'     => $tasks,
            ],
            'laminas-cli' => [
                'commands' => array_combine(array_keys($tasks), array_keys($tasks)),
            ],
        ]);

        return new SchedulerFactory(
            $config,
            $logger,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/Fixture/console.php'],
            static fn (): StorageInterface => $store instanceof FaultyStore
                ? new FaultyStorage($store, new FilesystemStorage($config), $cache)
                : new FilesystemStorage($config),
        );
    }

    /**
     * A call is a new scheduler: start what is due, release the lock, wait for the children.
     *
     * @return int how many tasks were started by this call
     */
    private function call(SchedulerFactory $factory): int
    {
        $before    = $this->started();
        $scheduler = $factory->create(new BufferedOutput());
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        return $this->started() - $before;
    }

    private function skipAsRoot(): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Root ignores file modes.');
        }
    }

    private function chmodTree(int $mode): void
    {
        foreach ([$this->dir . '/scheduler', ...glob($this->dir . '/scheduler/*', GLOB_ONLYDIR) ?: []] as $directory) {
            chmod($directory, $mode);
        }
    }

    private function warnings(): int
    {
        return count(array_filter($this->logs, static fn (array $log): bool => 'warning' === $log[0]));
    }

    private function skipped(): int
    {
        return count(array_filter($this->logs, static fn (array $log): bool => str_contains($log[1], ' skipped')));
    }

    private function started(): int
    {
        return count(array_filter($this->logs, static fn (array $log): bool => str_ends_with($log[1], ' started')));
    }
}
