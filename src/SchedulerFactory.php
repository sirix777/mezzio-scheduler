<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use Closure;
use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
use Stringable;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Logger\ConsoleLogger;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Lock\LockFactory;

use function getenv;
use function sprintf;

/**
 * @internal
 */
final readonly class SchedulerFactory
{
    /**
     * @param non-empty-list<string>      $consoleCommand
     * @param Closure(): StorageInterface $storage
     */
    public function __construct(
        private SchedulerConfig $config,
        private ?LoggerInterface $logger,
        private ClockInterface $clock,
        private array $consoleCommand,
        private Closure $storage,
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
        // Everything is validated before the storage is built, which may create directories or connect.
        $this->config->stateDir();
        $this->config->storageClient();
        $lockName       = $this->config->prefixed('schedule');
        $taskLockPrefix = $this->config->prefixed('task.');
        $cacheNamespace = $this->config->cacheNamespace();

        $storage = ($this->storage)();
        $locks   = new LockFactory($storage->lockStore());
        $logger  = $this->logger ?? new ConsoleLogger($output);
        $runner  = new TaskRunner($this->consoleCommand, $locks, $logger, $output, $taskLockPrefix);

        return new Scheduler(
            $tasks,
            $timezone,
            $runner,
            new StateCache($storage->cache($cacheNamespace), $storage instanceof Stringable ? (string) $storage : $storage::class),
            // Renewed by every tick; a ttl shorter than the sleep between two would drop the lock of a live worker.
            $locks->createLock($lockName, 300.0, false),
            $this->clock,
            $logger,
        );
    }
}
