<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\Command;

use const PHP_BINARY;

use Closure;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Sirix\Mezzio\Scheduler\Command\RunCommand;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use SirixTest\Mezzio\Scheduler\TemporaryDirectory;
use Stringable;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

use function array_combine;
use function array_keys;
use function file_get_contents;
use function pcntl_alarm;
use function str_contains;

final class RunCommandTest extends TestCase
{
    use TemporaryDirectory;

    private string $dir;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir   = $this->temporaryPath('scheduler-run');
        $this->clock = new MockClock('2026-12-21 10:00:01', 'UTC');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
        $this->removeTree($this->dir . '-marker');
    }

    public function testItExitsWithZeroWhenAllTasksSucceed(): void
    {
        $factory = $this->factory([
            'a' => ['ok'],
            'b' => ['ok'],
        ]);

        self::assertSame(0, $this->execute($factory, due: true));
    }

    public function testItExitsWithOneAndStillFinishesTheOtherTask(): void
    {
        $factory = $this->factory([
            'a' => ['fail'],
            'b' => ['sleep', $this->dir . '-marker'],
        ]);

        self::assertSame(1, $this->execute($factory, due: true));
        self::assertSame('done', file_get_contents($this->dir . '-marker'));
    }

    public function testASkippedRunIsNotAFailure(): void
    {
        $factory = $this->factory([
            'a' => ['sleep', $this->dir . '-marker'],
        ]);
        $this->execute($factory, due: false);
        $this->clock->modify('10:01:01');
        $running = $factory->create(new BufferedOutput());
        $running->startDue();
        $running->release();
        $this->clock->modify('10:02:01');

        $tester = new CommandTester(new RunCommand($factory));

        try {
            self::assertSame(0, $tester->execute([]));
            self::assertStringContainsString('Scheduled task a skipped, still running', $tester->getDisplay());
        } finally {
            $running->wait();
        }
    }

    public function testItReleasesTheCheckpointLockBeforeItWaits(): void
    {
        $free    = null;
        $factory = $this->factory([
            'a' => ['ok'],
        ], logger: $this->logger(function(string $message) use (&$free): void {
            if (str_contains($message, ' finished')) {
                $free = (new LockFactory(new FlockStore($this->dir)))->createLock('schedule', null)->acquire();
            }
        }));

        self::assertSame(0, $this->execute($factory, due: true));
        self::assertTrue($free);
    }

    public function testATaskFinishesWhenItsStartCannotBeLogged(): void
    {
        $factory = $this->factory([
            'a' => ['sleep', $this->dir . '-marker'],
        ], logger: $this->failingLogger(' started'));

        $this->assertLoggerFailure($factory, 'a');
        self::assertSame('done', file_get_contents($this->dir . '-marker'));
    }

    public function testOtherTasksFinishWhenAResultCannotBeLogged(): void
    {
        $factory = $this->factory([
            'a' => ['ok'],
            'b' => ['sleep', $this->dir . '-marker'],
        ], logger: $this->failingLogger(' finished'));

        $this->assertLoggerFailure($factory, 'a');
        self::assertSame('done', file_get_contents($this->dir . '-marker'));
    }

    public function testItExitsWithZeroWithoutTasks(): void
    {
        self::assertSame(0, $this->execute($this->factory([]), due: true));
    }

    public function testItThrowsOnAnInvalidConfig(): void
    {
        $factory = $this->factory([], 'Mars/Base');

        try {
            $this->execute($factory, due: false);
            self::fail('Expected an exception.');
        } catch (SchedulerException) {
            self::assertDirectoryDoesNotExist($this->dir);
        }
    }

    public function testItIsNamedForLazyLoading(): void
    {
        $command = new RunCommand($this->factory([]));

        self::assertSame('schedule:run', $command->getName());
        self::assertNotSame('', $command->getDescription());
    }

    /**
     * @param bool $due whether a first call is made so that the next one finds the tasks due
     */
    private function execute(SchedulerFactory $factory, bool $due): int
    {
        $tester = new CommandTester(new RunCommand($factory));
        if ($due) {
            $tester->execute([]);
            $this->clock->modify('10:01:01');
        }

        return $tester->execute([]);
    }

    private function assertLoggerFailure(SchedulerFactory $factory, string $task): void
    {
        // The hard limit of a wait that never ends: the default action of SIGALRM ends the test run.
        pcntl_alarm(15);

        try {
            $this->execute($factory, due: true);
            self::fail('Expected an exception.');
        } catch (RuntimeException $exception) {
            self::assertSame('cannot log ' . $task, $exception->getMessage());
        } finally {
            pcntl_alarm(0);
        }
    }

    private function failingLogger(string $word): AbstractLogger
    {
        return $this->logger(static function(string $message, array $context) use ($word): void {
            if (str_contains($message, $word)) {
                throw new RuntimeException('cannot log ' . $context['task']);
            }
        });
    }

    /**
     * @param Closure(string, array<string, mixed>): void $onMessage
     */
    private function logger(Closure $onMessage): AbstractLogger
    {
        return new class($onMessage) extends AbstractLogger {
            /** @param Closure(string, array<string, mixed>): void $onMessage */
            public function __construct(private readonly Closure $onMessage) {}

            /** @param array<string, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                ($this->onMessage)((string) $message, $context);
            }
        };
    }

    /**
     * @param array<string, list<string>> $tasks command name to arguments
     */
    private function factory(array $tasks, string $timezone = 'UTC', ?LoggerInterface $logger = null): SchedulerFactory
    {
        $entries = [];
        foreach ($tasks as $name => $arguments) {
            $entries[$name] = [
                'cron'      => '* * * * *',
                'arguments' => $arguments,
            ];
        }

        $config = new SchedulerConfig([
            'scheduler'   => [
                'state_dir' => $this->dir,
                'timezone'  => $timezone,
                'tasks'     => $entries,
            ],
            'laminas-cli' => [
                'commands' => array_combine(array_keys($tasks), array_keys($tasks)),
            ],
        ]);

        return new SchedulerFactory(
            $config,
            $logger,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/../Fixture/console.php'],
            static fn (): FilesystemStorage => new FilesystemStorage($config),
        );
    }
}
