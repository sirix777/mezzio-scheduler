<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Process\Process;
use Throwable;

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
     * @var array<int, array{Task, Process, LockInterface, float}>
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
    ) {}

    public function start(Task $task): void
    {
        $begin = microtime(true);
        $lock  = $this->lockFactory->createLock($this->lockPrefix . $task->name, null);

        try {
            if (! $lock->acquire()) {
                $this->logger->warning('Scheduled task {task} skipped, still running', [
                    'task' => $task->name,
                ]);

                return;
            }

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
            $lock->release();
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
        $this->running[] = [$task, $process, $lock, $begin];
        $this->logger->info('Scheduled task {task} started', [
            'task' => $task->name,
        ]);
    }

    public function poll(): bool
    {
        foreach ($this->running as $key => [$task, $process, $lock, $begin]) {
            if ($process->isRunning()) {
                continue;
            }

            unset($this->running[$key]);
            $lock->release();

            if (0 === $process->getExitCode()) {
                $this->logger->info('Scheduled task {task} finished in {duration}s', [
                    'task'     => $task->name,
                    'duration' => self::duration($begin),
                ]);

                continue;
            }

            $this->fail($task, $process->getExitCode(), $begin);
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
