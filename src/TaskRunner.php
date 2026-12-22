<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use const INF;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\Exception\LockConflictedException;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Process\Process;
use Throwable;

use function array_keys;
use function array_map;
use function in_array;
use function microtime;
use function round;
use function usleep;

/**
 * @internal
 */
final class TaskRunner
{
    /**
     * Set for every task to its name, so that a scheduler started by a task can tell.
     */
    public const string TASK_ENV = 'SIRIX_SCHEDULER_TASK';

    /**
     * Holding the Process objects matters: a destroyed Process kills its running child.
     *
     * @var array<int, array{Task, Process, LockInterface, float, float}> the last float is the next lock refresh
     */
    private array $running = [];

    private bool $failed = false;

    /**
     * @param non-empty-list<string> $consoleCommand e.g. [PHP_BINARY, 'vendor/bin/laminas']
     */
    public function __construct(
        private readonly array $consoleCommand,
        private readonly LockFactory $lockFactory,
        private readonly LoggerInterface $logger,
        private readonly OutputInterface $output,
        private readonly string $lockPrefix = 'task.',
        // A shared store drops a lock that nobody refreshes; a flock store ignores both values.
        private readonly float $lockTtl = 300.0,
        private readonly float $refreshInterval = 60.0,
    ) {}

    public function start(Task $task): void
    {
        $begin = microtime(true);
        $lock  = $this->lockFactory->createLock($this->lockPrefix . $task->name, $this->lockTtl, false);

        try {
            // The own list too: a flushed shared store grants a lock that this process still counts on.
            $skip = in_array($task->name, array_map(static fn (array $run): string => $run[0]->name, $this->running), true) || ! $lock->acquire();
        } catch (LockExceptionInterface $exception) {
            // The store failed, not the task: the caller must keep this run for later.
            try {
                $this->release($task, $lock);
            } catch (Throwable) {
                // Only the logger can throw here, and the caller needs the lock failure to keep the run.
            }

            throw $exception;
        }

        if ($skip) {
            $this->logger->warning('Scheduled task {task} skipped, still running', [
                'task' => $task->name,
            ]);

            return;
        }

        try {
            $process = new Process([...$this->consoleCommand, $task->name, ...$task->arguments], null, [
                self::TASK_ENV => $task->name,
            ]);
            $process->setTimeout(null);
            $process->disableOutput();
            $process->start(function(string $type, string $data): void {
                $target = Process::ERR === $type && $this->output instanceof ConsoleOutputInterface
                    ? $this->output->getErrorOutput()
                    : $this->output;
                $target->write($data, false, OutputInterface::OUTPUT_RAW);
            });
        } catch (Throwable $e) {
            $this->release($task, $lock);
            $this->failed = true;
            // Only the class: the message of a start failure can hold the command line with its arguments.
            $this->logger->error('Scheduled task {task} could not start, failed with {error} after {duration}s', [
                'task'     => $task->name,
                'error'    => $e::class,
                'duration' => self::duration($begin),
            ]);

            return;
        }

        // Before logging: if the logger throws, the child must survive.
        $this->running[] = [$task, $process, $lock, $begin, $begin + $this->refreshInterval];
        $this->logger->info('Scheduled task {task} started', [
            'task' => $task->name,
        ]);
    }

    public function poll(): bool
    {
        $failure = null;

        foreach (array_keys($this->running) as $key) {
            try {
                $this->check($key);
            } catch (Throwable $exception) {
                // A throwing logger must not keep the other locks from being refreshed.
                $failure ??= $exception;
            }
        }

        if ($failure instanceof Throwable) {
            throw $failure;
        }

        return [] !== $this->running;
    }

    public function wait(): void
    {
        $failure = null;

        do {
            try {
                $running = $this->poll();
            } catch (Throwable $exception) {
                // Leaving now would kill the children that still run.
                $failure ??= $exception;
                $running = true;
            }

            if ($running) {
                usleep(100_000);
            }
        } while ($running);

        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }

    public function hasFailures(): bool
    {
        return $this->failed;
    }

    private function check(int $key): void
    {
        [$task, $process, $lock, $begin, $refreshAt] = $this->running[$key];

        if ($process->isRunning()) {
            if (microtime(true) >= $refreshAt) {
                $this->running[$key][4] = $this->refresh($task, $lock);
            }

            return;
        }

        unset($this->running[$key]);
        $this->release($task, $lock);

        if (0 === $process->getExitCode()) {
            $this->logger->info('Scheduled task {task} finished in {duration}s', [
                'task'     => $task->name,
                'duration' => self::duration($begin),
            ]);

            return;
        }

        $this->fail($task, $process->getExitCode(), $begin);
    }

    /**
     * @return float when to refresh next
     */
    private function refresh(Task $task, LockInterface $lock): float
    {
        try {
            $lock->refresh();
        } catch (LockConflictedException) {
            $this->logger->error('Scheduled task {task} lost its lock and may be started again while it runs', [
                'task' => $task->name,
            ]);

            return INF;
        } catch (LockExceptionInterface $e) {
            $this->logger->warning('Scheduled task {task} could not refresh its lock, failed with {error}', [
                'task'  => $task->name,
                'error' => $e::class,
            ]);
        }

        return microtime(true) + $this->refreshInterval;
    }

    private function release(Task $task, LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (LockReleasingException) {
            // A store that expires locks frees this one later.
            $this->logger->warning('Scheduled task {task} could not release its lock', [
                'task' => $task->name,
            ]);
        }
    }

    private function fail(Task $task, ?int $exitCode, float $begin): void
    {
        $this->failed = true;
        $this->logger->error('Scheduled task {task} failed with exit code {exit_code} after {duration}s', [
            'task'      => $task->name,
            'exit_code' => $exitCode,
            'duration'  => self::duration($begin),
        ]);
    }

    private static function duration(float $begin): float
    {
        return round(microtime(true) - $begin, 3);
    }
}
