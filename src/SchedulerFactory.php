<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;

use function getenv;
use function is_dir;
use function is_writable;
use function mkdir;
use function sprintf;

/**
 * @internal
 */
final readonly class SchedulerFactory
{
    /**
     * @param non-empty-list<string> $consoleCommand
     */
    public function __construct(
        private SchedulerConfig $config,
        private ?LoggerInterface $logger,
        private ClockInterface $clock,
        private array $consoleCommand,
    ) {}

    /**
     * @throws SchedulerException
     */
    public function create(OutputInterface $output): Scheduler
    {
        // The config check misses a container alias or a command that starts the scheduler itself. A nested worker would
        // wait for its parent's lock while the parent waits for it to exit.
        $outerTask = getenv(TaskRunner::TASK_ENV);
        if (false !== $outerTask) {
            throw new SchedulerException(sprintf('Scheduled task "%s" cannot start the scheduler.', $outerTask));
        }

        $tasks    = $this->config->tasks();
        $timezone = $this->config->timezone();
        $stateDir = $this->config->stateDir();

        // mkdir() warns on failure and loses a race with another process; the checks below are the real signal.
        if (! is_dir($stateDir) && ! @mkdir($stateDir, 0o777, true) && ! is_dir($stateDir)) {
            throw new SchedulerException(sprintf('Scheduler state directory "%s" cannot be created.', $stateDir));
        }

        if (! is_writable($stateDir)) {
            throw new SchedulerException(sprintf('Scheduler state directory "%s" is not writable.', $stateDir));
        }

        $locks  = new LockFactory(new FlockStore($stateDir));
        $logger = $this->logger ?? new ConsoleLogger($output);
        $runner = new TaskRunner($this->consoleCommand, $locks, $logger, $output);

        return new Scheduler(
            $tasks,
            $timezone,
            $runner,
            new StateCache(new FilesystemAdapter('scheduler', 0, $stateDir), $stateDir),
            // No ttl: a ttl would expire while the worker lives, and the default of 300 s would make it drop its own lock.
            $locks->createLock('schedule', null),
            $this->clock,
            $logger,
        );
    }
}
