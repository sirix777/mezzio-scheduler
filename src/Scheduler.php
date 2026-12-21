<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use DateTimeZone;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockExceptionInterface;
use Symfony\Component\Lock\LockInterface;
use Symfony\Component\Scheduler\Exception\ExceptionInterface as SchedulerExceptionInterface;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;
use Symfony\Component\Scheduler\Schedule;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @internal
 */
final readonly class Scheduler
{
    private MessageGenerator $generator;

    /**
     * @param list<Task> $tasks
     */
    public function __construct(
        array $tasks,
        DateTimeZone $timezone,
        private TaskRunner $runner,
        CacheInterface $cache,
        private LockInterface $lock,
        ClockInterface $clock,
    ) {
        $schedule = (new Schedule())->stateful($cache)->lock($lock)->processOnlyLastMissedRun(true);

        foreach ($tasks as $task) {
            $schedule->add(null !== $task->cron
                ? RecurringMessage::cron($task->cron, $task, $timezone)
                : RecurringMessage::every((int) $task->every, $task));
        }

        $this->generator = new MessageGenerator($schedule, 'scheduler', $clock);
    }

    public function startDue(): void
    {
        try {
            foreach ($this->generator->getMessages() as $task) {
                // The generator is typed as yielding objects; only tasks go in.
                if ($task instanceof Task) {
                    $this->runner->start($task);
                }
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
}
