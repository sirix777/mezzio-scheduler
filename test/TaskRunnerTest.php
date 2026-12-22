<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use const JSON_THROW_ON_ERROR;
use const PHP_BINARY;

use Exception;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Sirix\Mezzio\Scheduler\Task;
use Sirix\Mezzio\Scheduler\TaskRunner;
use SirixTest\Mezzio\Scheduler\TestAsset\FaultyStore;
use Stringable;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\FlockStore;

use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function file_get_contents;
use function gc_collect_cycles;
use function glob;
use function json_decode;
use function json_encode;
use function microtime;
use function mkdir;
use function rmdir;
use function str_contains;
use function strlen;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class TaskRunnerTest extends TestCase
{
    private string $dir;

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $logs = [];

    private BufferedOutput $output;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/scheduler-runner-' . uniqid('', true);
        mkdir($this->dir . '/locks', 0o777, true);
        $this->output = new BufferedOutput();
    }

    protected function tearDown(): void
    {
        array_map(unlink(...), glob($this->dir . '/locks/*') ?: []);
        rmdir($this->dir . '/locks');
        array_map(unlink(...), glob($this->dir . '/*') ?: []);
        rmdir($this->dir);
    }

    public function testItLogsSuccess(): void
    {
        $runner = $this->runner();
        $runner->start($this->task('ok'));
        $runner->wait();

        self::assertSame([
            'task' => 't',
        ], $this->context('info', 'started'));
        $finished = $this->context('info', 'finished');
        self::assertSame('t', ($finished ?? [])['task'] ?? null);
        self::assertIsFloat(($finished ?? [])['duration'] ?? null);
        self::assertFalse($runner->hasFailures());
    }

    public function testItReportsFailureAndKeepsOthersRunning(): void
    {
        $runner = $this->runner();
        $runner->start($this->task('fail'));
        $runner->start($this->task('sleep', [$this->dir . '/slept'], 'other'));
        $runner->wait();

        $failed = $this->context('error', 'failed');
        self::assertSame('t', $failed['task'] ?? null);
        self::assertSame(3, $failed['exit_code'] ?? null);
        self::assertIsFloat($failed['duration'] ?? null);
        self::assertFileExists($this->dir . '/slept');
        self::assertTrue($runner->hasFailures());
    }

    public function testItTreatsASignalledProcessAsFailed(): void
    {
        $runner = $this->runner();
        $runner->start($this->task('kill'));
        $runner->wait();

        self::assertNotNull($this->context('error', 'failed'));
        self::assertNull($this->context('info', 'finished'));
        self::assertTrue($runner->hasFailures());
    }

    public function testItReportsAProcessThatCannotStart(): void
    {
        $runner = $this->runner(['/nope/php']);
        $runner->start($this->task('ok'));
        $runner->wait();

        self::assertNotNull($this->context('error', 'failed'));
        self::assertTrue($runner->hasFailures());
        // The lock was released.
        self::assertTrue($this->factory()->createLock('task.t', null)->acquire());
    }

    public function testItReportsATaskThatCannotBeLocked(): void
    {
        $store = new class implements PersistingStoreInterface {
            public function save(Key $key): void
            {
                throw new Exception('store down s3cret');
            }

            public function delete(Key $key): void {}

            public function exists(Key $key): bool
            {
                return false;
            }

            public function putOffExpiration(Key $key, float $ttl): void {}
        };
        $runner = new TaskRunner([PHP_BINARY, __DIR__ . '/Fixture/console.php'], new LockFactory($store), $this->logger(), $this->output);

        try {
            $runner->start($this->task('ok', ['s3cret']));
            self::fail('Expected an exception.');
        } catch (LockAcquiringException $exception) {
            self::assertStringNotContainsString('s3cret', $exception->getMessage());
        }

        self::assertSame([], $this->logs);
        self::assertFalse($runner->poll());
    }

    public function testItRunsTasksInParallel(): void
    {
        $runner = $this->runner();
        // Each one fails unless it sees the other running.
        $runner->start($this->task('meet', [$this->dir . '/a', $this->dir . '/b'], 'a'));
        $runner->start($this->task('meet', [$this->dir . '/b', $this->dir . '/a'], 'b'));
        $runner->wait();

        self::assertCount(2, $this->messages('info', 'finished'));
        self::assertFalse($runner->hasFailures());
    }

    public function testItSkipsATaskThatIsStillRunning(): void
    {
        $runner = $this->runner();
        $other  = $this->runner();
        $task   = $this->task('sleep', [$this->dir . '/slept']);
        $runner->start($task);
        $runner->start($task);
        $other->start($task);

        self::assertCount(1, $this->messages('info', 'started'));
        self::assertCount(2, $this->messages('warning', 'skipped'));
        self::assertSame([
            'task' => 't',
        ], $this->context('warning', 'skipped'));
        self::assertFalse($runner->hasFailures());

        $runner->wait();
        $runner->start($task);
        self::assertCount(2, $this->messages('info', 'started'));
        $runner->wait();
    }

    public function testItDoesNotStartATaskItIsRunningWhenTheStoreLostTheLock(): void
    {
        // Grants every lock, like a shared store that was flushed.
        $store = new class implements PersistingStoreInterface {
            public function save(Key $key): void {}

            public function delete(Key $key): void {}

            public function exists(Key $key): bool
            {
                return false;
            }

            public function putOffExpiration(Key $key, float $ttl): void {}
        };
        $runner = new TaskRunner([PHP_BINARY, __DIR__ . '/Fixture/console.php'], new LockFactory($store), $this->logger(), $this->output);
        $runner->start($this->task('sleep', [$this->dir . '/slept']));
        $runner->start($this->task('sleep', [$this->dir . '/slept']));

        self::assertCount(1, $this->messages('info', 'started'));
        self::assertCount(1, $this->messages('warning', 'skipped'));
        $runner->wait();
    }

    public function testItPassesArgumentsUnchanged(): void
    {
        $arguments = ['a b', '$HOME', ';ls', "it's", ''];
        $runner    = $this->runner();
        $runner->start($this->task('args', [$this->dir . '/args', ...$arguments]));
        $runner->wait();

        self::assertSame($arguments, json_decode((string) file_get_contents($this->dir . '/args'), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testItForwardsLargeOutput(): void
    {
        $output = new class extends BufferedOutput implements ConsoleOutputInterface {
            public BufferedOutput $error;

            public function __construct()
            {
                parent::__construct();
                $this->error = new BufferedOutput();
            }

            public function getErrorOutput(): BufferedOutput
            {
                return $this->error;
            }

            public function setErrorOutput(OutputInterface $error): void {}

            public function section(): ConsoleSectionOutput
            {
                throw new Exception('unused');
            }
        };
        $runner = new TaskRunner([PHP_BINARY, __DIR__ . '/Fixture/console.php'], $this->factory(), $this->logger(), $output);
        $begin  = microtime(true);
        $runner->start($this->task('flood'));
        $runner->wait();

        self::assertLessThan(30, microtime(true) - $begin);
        self::assertSame(1024 * 1024, strlen($output->fetch()));
        self::assertSame(1024 * 1024, strlen($output->error->fetch()));
    }

    public function testItWritesStderrToTheSameOutputWhenThereIsNoErrorOutput(): void
    {
        $runner = $this->runner();
        $runner->start($this->task('flood'));
        $runner->wait();

        self::assertSame(2 * 1024 * 1024, strlen($this->output->fetch()));
    }

    public function testItDoesNotInterpretConsoleTags(): void
    {
        $runner = $this->runner();
        $runner->start($this->task('tags'));
        $runner->wait();

        self::assertSame('<info>x</info>', $this->output->fetch());
    }

    public function testItNeverLogsArguments(): void
    {
        $runner = $this->runner();
        $runner->start($this->task('args', [$this->dir . '/args', 's3cret']));
        $runner->wait();

        self::assertStringNotContainsString('s3cret', json_encode($this->logs, JSON_THROW_ON_ERROR));
    }

    public function testItRefreshesTheLockOfARunningTask(): void
    {
        $store  = new FaultyStore($this->dir . '/locks');
        $runner = $this->refreshingRunner($store);
        $runner->start($this->task('sleep', [$this->dir . '/slept']));
        $runner->wait();

        self::assertGreaterThan(1, count($store->refreshes));
        self::assertSame([300.0], array_values(array_unique($store->refreshes)));
    }

    public function testItRetriesAFailedRefresh(): void
    {
        $store                 = new FaultyStore($this->dir . '/locks');
        $store->refreshFailure = static fn (int $call): ?Exception => 2 === $call ? new Exception('store down') : null;
        $runner                = $this->refreshingRunner($store);
        $runner->start($this->task('sleep', [$this->dir . '/slept']));
        $runner->wait();

        self::assertCount(1, $this->messages('warning', 'refresh'));
        self::assertSame('t', ($this->context('warning', 'refresh') ?? [])['task'] ?? null);
        self::assertGreaterThan(2, count($store->refreshes));
        self::assertFalse($runner->hasFailures());
    }

    public function testItReportsALostLockAndKeepsWaiting(): void
    {
        $store                 = new FaultyStore($this->dir . '/locks');
        $store->refreshFailure = static fn (int $call): ?Exception => $call > 1 ? new LockConflictedException() : null;
        $runner                = $this->refreshingRunner($store);
        $runner->start($this->task('sleep', [$this->dir . '/slept']));
        $runner->wait();

        self::assertCount(1, $this->messages('error', 'lost'));
        self::assertCount(2, $store->refreshes);
        self::assertFileExists($this->dir . '/slept');
        self::assertFalse($runner->hasFailures());
    }

    public function testItWaitsForTasksWhenALockCannotBeReleased(): void
    {
        $store  = new FaultyStore($this->dir . '/locks');
        $runner = $this->refreshingRunner($store);
        $runner->start($this->task('ok', name: 'a'));
        $runner->start($this->task('sleep', [$this->dir . '/slept'], 'b'));
        $store->releaseFailure = new Exception('store down');
        $runner->wait();
        gc_collect_cycles();

        self::assertCount(2, $this->messages('warning', 'release'));
        self::assertCount(2, $this->messages('info', 'finished'));
        self::assertFalse($runner->hasFailures());
    }

    public function testItReportsAStartFailureWhenTheReleaseFailsToo(): void
    {
        $store                 = new FaultyStore($this->dir . '/locks');
        $store->releaseFailure = new Exception('store down');
        $runner                = $this->refreshingRunner($store);
        // A null byte cannot be passed to a process, so it fails to start.
        $runner->start($this->task("o\0k"));

        self::assertNotNull($this->context('error', 'could not start'));
        self::assertNotNull($this->context('warning', 'release'));
        self::assertTrue($runner->hasFailures());
    }

    public function testItRefreshesTheOtherLocksWhenTheLoggerThrows(): void
    {
        $store                 = new FaultyStore($this->dir . '/locks');
        $store->refreshFailure = static fn (int $call, Key $key): ?Exception => $call > 2 && 'task.a' === (string) $key ? new LockConflictedException() : null;
        $logger                = new class extends AbstractLogger {
            /** @param array<string, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (str_contains((string) $message, 'lost')) {
                    throw new RuntimeException('logger down');
                }
            }
        };
        $runner = new TaskRunner([PHP_BINARY, __DIR__ . '/Fixture/console.php'], new LockFactory($store), $logger, $this->output, refreshInterval: 0.0);
        $runner->start($this->task('sleep', [$this->dir . '/slept'], 'a'));
        $runner->start($this->task('sleep', [$this->dir . '/slept'], 'b'));

        try {
            $runner->wait();
            self::fail('Expected the logger to throw.');
        } catch (RuntimeException) {
            self::assertGreaterThan(1, count(array_keys($store->refreshed, 'task.b', true)));
        }
    }

    public function testALoggerThatThrowsDoesNotHideTheLockFailure(): void
    {
        $store                 = new FaultyStore($this->dir . '/locks');
        $store->saveFailure    = static fn (): Exception => new Exception('store down');
        $store->releaseFailure = new Exception('store down');
        $logger                = new class extends AbstractLogger {
            /** @param array<string, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                throw new RuntimeException('logger down');
            }
        };
        $runner = new TaskRunner([PHP_BINARY, __DIR__ . '/Fixture/console.php'], new LockFactory($store), $logger, $this->output);

        $this->expectException(LockAcquiringException::class);
        $runner->start($this->task('ok'));
    }

    private function refreshingRunner(FaultyStore $store): TaskRunner
    {
        return new TaskRunner(
            [PHP_BINARY, __DIR__ . '/Fixture/console.php'],
            new LockFactory($store),
            $this->logger(),
            $this->output,
            refreshInterval: 0.0,
        );
    }

    /**
     * @param null|non-empty-list<string> $command
     */
    private function runner(?array $command = null): TaskRunner
    {
        return new TaskRunner($command ?? [PHP_BINARY, __DIR__ . '/Fixture/console.php'], $this->factory(), $this->logger(), $this->output);
    }

    private function factory(): LockFactory
    {
        return new LockFactory(new FlockStore($this->dir . '/locks'));
    }

    /**
     * @param list<string> $arguments
     */
    private function task(string $mode, array $arguments = [], string $name = 't'): Task
    {
        return new Task($name, null, 60, [$mode, ...$arguments], 'config');
    }

    private function logger(): AbstractLogger
    {
        return new class($this->logs) extends AbstractLogger {
            /** @param list<array{string, string, array<string, mixed>}> $logs */
            public function __construct(private array &$logs) {}

            /** @param array<string, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message, $context];
            }
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function messages(string $level, string $word): array
    {
        return array_values(array_map(
            static fn (array $log): array => $log[2],
            array_filter($this->logs, static fn (array $log): bool => $log[0] === $level && str_contains($log[1], $word)),
        ));
    }

    /**
     * @return null|array<string, mixed>
     */
    private function context(string $level, string $word): ?array
    {
        return $this->messages($level, $word)[0] ?? null;
    }
}
