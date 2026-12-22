<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\Command;

use const PHP_BINARY;
use const SIG_DFL;
use const SIGALRM;
use const SIGINT;
use const SIGTERM;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sirix\Mezzio\Scheduler\Command\WorkCommand;
use Sirix\Mezzio\Scheduler\Scheduler;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use Sirix\Mezzio\Scheduler\Task;
use Sirix\Mezzio\Scheduler\TaskRunner;
use SirixTest\Mezzio\Scheduler\TemporaryDirectory;
use SirixTest\Mezzio\Scheduler\TestAsset\CountingLogger;
use Stringable;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Contracts\Cache\CacheInterface;

use function file_get_contents;
use function pcntl_alarm;
use function pcntl_async_signals;
use function pcntl_signal;
use function str_contains;

final class WorkCommandTest extends TestCase
{
    use TemporaryDirectory;

    private string $dir;

    private bool $asyncSignals;

    protected function setUp(): void
    {
        $this->dir          = $this->temporaryPath('scheduler-work');
        $this->asyncSignals = pcntl_async_signals();
        pcntl_async_signals(true);
    }

    protected function tearDown(): void
    {
        pcntl_alarm(0);
        pcntl_signal(SIGTERM, SIG_DFL);
        pcntl_signal(SIGINT, SIG_DFL);
        pcntl_signal(SIGALRM, SIG_DFL);
        pcntl_async_signals($this->asyncSignals);
        $this->removeTree($this->dir);
        $this->removeTree($this->dir . '-marker');
    }

    public function testItStopsOnSignalAfterRunningTasksFinish(): void
    {
        $logger  = new CountingLogger();
        $factory = $this->factory($logger);
        $command = new WorkCommand($factory, true);
        $this->routeSignals($command);

        self::assertSame(0, (new CommandTester($command))->execute([]));
        self::assertSame('done', file_get_contents($this->dir . '-marker'));
        self::assertSame(1, $logger->count('Scheduled task {task} started'));
    }

    public function testItExitsWithZeroWhenATaskFailed(): void
    {
        $logger  = new CountingLogger();
        $command = new WorkCommand($this->factory($logger, 'term-parent-and-fail'), true);
        $this->routeSignals($command);

        self::assertSame(0, (new CommandTester($command))->execute([]));
        self::assertSame(1, $logger->count('failed with exit code'));
    }

    public function testItLetsTasksFinishWhenTheStateCannotBeSaved(): void
    {
        $logger = new CountingLogger();
        $locks  = new LockFactory(new InMemoryStore());
        $cache  = new class($logger) implements CacheInterface {
            private readonly ArrayAdapter $inner;

            public function __construct(private readonly CountingLogger $logger)
            {
                $this->inner = new ArrayAdapter();
            }

            /**
             * @param null|array<string, mixed> $metadata
             */
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                if (0 < $this->logger->count('Scheduled task {task} started')) {
                    throw new RuntimeException('cache is gone');
                }

                return $this->inner->get($key, $callback, $beta);
            }

            public function delete(string $key): bool
            {
                return $this->inner->delete($key);
            }
        };
        $scheduler = new Scheduler(
            [new Task('sleep', null, 1, ['sleep', $this->dir . '-marker'], 'config')],
            new DateTimeZone('UTC'),
            new TaskRunner([PHP_BINARY, __DIR__ . '/../Fixture/console.php'], $locks, $logger, new BufferedOutput()),
            $cache,
            $locks->createLock('schedule', null),
            new Clock(),
            $logger,
        );
        $command = new WorkCommand($this->factory(null), true);
        $this->routeSignals($command);

        try {
            $command->work($scheduler);
            self::fail('Expected an exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('cache is gone', $exception->getMessage());
        }

        self::assertSame('done', file_get_contents($this->dir . '-marker'));
    }

    public function testItStartsNoFurtherTasksAfterASignal(): void
    {
        $logger  = new CountingLogger();
        $locks   = new LockFactory(new InMemoryStore());
        $command = new WorkCommand($this->factory(null), true);
        $clock   = new MockClock('2026-12-21 10:00:01', 'UTC');
        // Handles the signal while the first of two due tasks is being started.
        $stopOnStart = new class($command, $logger) extends AbstractLogger {
            public function __construct(private readonly WorkCommand $command, private readonly CountingLogger $logger) {}

            /**
             * @param array<string, mixed> $context
             * @param mixed                $level
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logger->log($level, $message, $context);
                $this->command->handleSignal(SIGTERM);
            }
        };
        $scheduler = new Scheduler(
            [new Task('a', '* * * * *', null, ['ok'], 'config'), new Task('b', '* * * * *', null, ['ok'], 'config')],
            new DateTimeZone('UTC'),
            new TaskRunner([PHP_BINARY, __DIR__ . '/../Fixture/console.php'], $locks, $stopOnStart, new BufferedOutput()),
            new ArrayAdapter(),
            $locks->createLock('schedule', null),
            $clock,
            $logger,
        );
        $scheduler->startDue();
        $clock->modify('10:01:01');

        $command->work($scheduler);

        self::assertSame(1, $logger->count('Scheduled task {task} started'));
    }

    public function testItRefusesToStartWithoutPcntl(): void
    {
        $command = new WorkCommand($this->factory(null), false);
        $tester  = new CommandTester($command);

        self::assertSame(1, $tester->execute([]));
        self::assertStringContainsString('ext-pcntl', $tester->getDisplay());
        self::assertSame([], $command->getSubscribedSignals());
    }

    public function testItSubscribesToTermAndInt(): void
    {
        $command = new WorkCommand($this->factory(null), true);

        self::assertSame([SIGTERM, SIGINT], $command->getSubscribedSignals());
        self::assertFalse($command->handleSignal(SIGTERM));
    }

    public function testItReleasesTheCheckpointLockWhenWaitingFails(): void
    {
        $locks  = new LockFactory(new InMemoryStore());
        $logger = new class extends AbstractLogger {
            /** @param array<string, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (str_contains((string) $message, 'finished')) {
                    throw new RuntimeException('logger down');
                }
            }
        };
        $runner    = new TaskRunner([PHP_BINARY, __DIR__ . '/../Fixture/console.php'], $locks, $logger, new BufferedOutput());
        $lock      = $locks->createLock('schedule');
        $scheduler = new Scheduler([], new DateTimeZone('UTC'), $runner, new ArrayAdapter(), $lock, new MockClock(), $logger);
        self::assertTrue($lock->acquire());
        $runner->start(new Task('t', null, 60, ['ok'], 'config'));
        $command = new WorkCommand($this->factory(null), true);
        $command->handleSignal(SIGTERM);

        try {
            $command->work($scheduler);
            self::fail('Expected the logger to throw.');
        } catch (RuntimeException) {
            self::assertFalse($lock->isAcquired());
        }
    }

    public function testItIsNamedForLazyLoading(): void
    {
        $command = new WorkCommand($this->factory(null), true);

        self::assertSame('schedule:work', $command->getName());
        self::assertNotSame('', $command->getDescription());
    }

    /**
     * Stands in for the console application, which routes signals to the command. SIGALRM is the hard limit
     * that ends a loop that never stops.
     */
    private function routeSignals(WorkCommand $command): void
    {
        $handler = static function(int $signal) use ($command): void {
            $command->handleSignal($signal);
        };
        pcntl_signal(SIGTERM, $handler);
        pcntl_signal(SIGALRM, $handler);
        pcntl_alarm(15);
    }

    private function factory(?LoggerInterface $logger, string $mode = 'term-parent'): SchedulerFactory
    {
        $config = new SchedulerConfig([
            'scheduler'   => [
                'state_dir' => $this->dir,
                'tasks'     => [
                    'term-parent' => [
                        'every'     => 1,
                        'arguments' => [$mode, $this->dir . '-marker'],
                    ],
                ],
            ],
            'laminas-cli' => [
                'commands' => [
                    'term-parent' => 'term-parent',
                ],
            ],
        ]);

        return new SchedulerFactory(
            $config,
            $logger,
            new Clock(),
            [PHP_BINARY, __DIR__ . '/../Fixture/console.php'],
            static fn (): FilesystemStorage => new FilesystemStorage($config),
        );
    }
}
