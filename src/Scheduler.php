<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use const PHP_INT_MAX;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\Exception\LockReleasingException;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Scheduler\Exception\ExceptionInterface as SchedulerExceptionInterface;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @internal
 */
final class Scheduler
{
    private const string NAME = 'scheduler';

    private readonly MessageGenerator $generator;

    private readonly Checkpoint $checkpoint;

    private readonly HoldableCache $cache;

    private readonly bool $hasTasks;

    private bool $warned = false;

    /**
     * @param list<Task> $tasks
     */
    public function __construct(
        array $tasks,
        DateTimeZone $timezone,
        private readonly TaskRunner $runner,
        CacheInterface $cache,
        private readonly LockInterface $lock,
        ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {
        $schedule = (new Schedule())->processOnlyLastMissedRun(true);

        foreach ($tasks as $task) {
            $schedule->add(null !== $task->cron
                ? RecurringMessage::cron($task->cron, $task, $timezone)
                : RecurringMessage::every((int) $task->every, $task));
        }

        $this->hasTasks   = [] !== $tasks;
        $this->cache      = new HoldableCache($cache);
        // The lock stays here: Symfony would extend it until the next due time, and a standby would wait that long.
        $this->checkpoint = new Checkpoint(self::NAME, null, $this->cache);
        $this->generator  = new MessageGenerator($schedule, self::NAME, $clock, $this->checkpoint);
    }

    /**
     * @param null|Closure(): bool $shouldStop asked before every start; the tasks left are due in the next process
     */
    public function startDue(?Closure $shouldStop = null): void
    {
        try {
            // Without tasks nothing is held back, and Symfony does not keep the lock.
            if ($this->hasTasks && ! $this->lock->acquire()) {
                $this->warnOnce();

                return;
            }

            $started = false;
            $index   = PHP_INT_MAX;
            $time    = null;
            $failure = null;
            foreach ($this->generator->getMessages() as $task) {
                if ($shouldStop instanceof Closure && $shouldStop()) {
                    $this->cache->held      = true;
                    $time                   = $this->checkpoint->time();
                    $index                  = $this->checkpoint->index();

                    break;
                }

                // The generator is typed as yielding objects; only tasks go in.
                if ($task instanceof Task) {
                    try {
                        $this->runner->start($task);
                        $started = true;
                    } catch (LockExceptionInterface $failure) {
                        // As when stopping: this task and the ones after it stay due.
                        $this->cache->held      = true;
                        $time                   = $this->checkpoint->time();
                        $index                  = $this->checkpoint->index();

                        break;
                    }
                }
            }

            // The generator is gone with the loop, and its save with it.
            $this->cache->held = false;

            if ($started || $time instanceof DateTimeImmutable) {
                // The stored index is a position in the task list. After a deploy that changes the list it would let a
                // finished run through again, so mark every position as done unless some are left.
                // In UTC, because Symfony 7.4.21 reads a time in the hour that clocks repeat back one hour off.
                try {
                    $this->checkpoint->save(($time ?? $this->checkpoint->time())->setTimezone(new DateTimeZone('UTC')), $index);
                } catch (SchedulerException|SchedulerExceptionInterface $exception) {
                    // With tasks left, the position is already stored and this write only puts it in UTC.
                    if (! $time instanceof DateTimeImmutable) {
                        throw $exception;
                    }

                    $this->logger->warning('The checkpoint could not be saved again in UTC');
                }
            }

            if ($failure instanceof LockExceptionInterface) {
                throw $failure;
            }
        } catch (LockExceptionInterface|SchedulerExceptionInterface $exception) {
            throw new SchedulerException($exception->getMessage(), 0, $exception);
        }
    }

    public function release(): void
    {
        try {
            $this->lock->release();
        } catch (LockReleasingException) {
            // Must not stop the caller from waiting for its tasks.
            $this->logger->warning('The checkpoint lock could not be released');
        }
    }

    public function poll(): bool
    {
        return $this->runner->poll();
    }

    public function wait(): void
    {
        $this->runner->wait();
    }

    public function hasFailures(): bool
    {
        return $this->runner->hasFailures();
    }

    private function warnOnce(): void
    {
        if (! $this->warned) {
            $this->warned = true;
            $this->logger->warning('No scheduled tasks are started while another scheduler, or a task left by a killed one, holds the checkpoint lock');
        }
    }
}
