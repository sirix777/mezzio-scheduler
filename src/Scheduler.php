<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use const PHP_INT_MAX;

use DateTimeZone;
use Psr\Log\LoggerInterface;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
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
        $this->checkpoint = new Checkpoint(self::NAME, $lock, $cache);
        $this->generator  = new MessageGenerator($schedule, self::NAME, $clock, $this->checkpoint);
    }

    public function startDue(): void
    {
        try {
            // Without tasks nothing is held back, and Symfony does not keep the lock.
            if ($this->hasTasks && ! $this->lock->acquire()) {
                $this->warnOnce();

                return;
            }

            $started = false;
            foreach ($this->generator->getMessages() as $task) {
                // The generator is typed as yielding objects; only tasks go in.
                if ($task instanceof Task) {
                    $this->runner->start($task);
                    $started = true;
                }
            }

            if ($started) {
                // The stored index is a position in the task list. After a deploy that changes the list it would let a
                // finished run through again, so mark every position as done.
                // In UTC, because Symfony 7.4.21 reads a time in the hour that clocks repeat back one hour off.
                $this->checkpoint->save($this->checkpoint->time()->setTimezone(new DateTimeZone('UTC')), PHP_INT_MAX);
            }
        } catch (LockExceptionInterface|SchedulerExceptionInterface $exception) {
            throw new SchedulerException($exception->getMessage(), 0, $exception);
        }
    }

    public function release(): void
    {
        $this->lock->release();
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
