<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use Closure;
use DateTimeImmutable;
use Sirix\Mezzio\Scheduler\Scheduler;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
use Sirix\Mezzio\Scheduler\Task;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Generator\Checkpoint;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;
use Symfony\Component\Scheduler\Trigger\PeriodicalTrigger;
use Throwable;

use function array_filter;
use function implode;
use function sprintf;
use function str_starts_with;

/**
 * @internal
 */
#[AsCommand(name: 'schedule:list', description: 'List the scheduled tasks and when they run next')]
final class ListCommand extends Command
{
    private const string FORMAT = 'Y-m-d H:i:s T';

    /** Seconds from 1970 to 3000; a float because it does not fit into a 32-bit integer. */
    private const float MAX_INTERVAL = 32_503_680_000.0;

    /**
     * @param Closure(): StorageInterface $storage
     */
    public function __construct(
        private readonly SchedulerConfig $config,
        private readonly ClockInterface $clock,
        private readonly Closure $storage,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // Everything is validated, also what this command does not use, so that it fails when the scheduler would.
        $tasks    = $this->config->tasks();
        $timezone = $this->config->timezone();
        $this->config->stateDir();
        $this->config->prefix();
        $this->config->storageClient();

        if ([] === $tasks) {
            $output->writeln('No scheduled tasks.');

            return Command::SUCCESS;
        }

        $now       = $this->clock->now()->setTimezone($timezone);
        $start     = null;
        $estimated = false;

        if ([] !== array_filter($tasks, static fn (Task $task): bool => null === $task->cron)) {
            try {
                $start     = $this->intervalStart($now);
                $estimated = ! $start instanceof DateTimeImmutable;
                $start ??= $now;
            } catch (Throwable $exception) {
                ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)->writeln(sprintf(
                    '<comment>The next run of interval tasks is unknown: %s</comment>',
                    OutputFormatter::escape($exception->getMessage()),
                ));
            }
        }

        $rows     = [];
        $footnote = false;

        foreach ($tasks as $task) {
            $nextRun  = $this->nextRun($task, $now, $start, $estimated);
            $footnote = $footnote || str_starts_with($nextRun, '~');
            $rows[]   = [
                $task->name,
                $task->cron ?? sprintf('every %d s', $task->every),
                implode(' ', $task->arguments),
                $nextRun,
                $task->source,
            ];
        }

        (new Table($output))->setHeaders(['Command', 'Schedule', 'Arguments', 'Next run', 'Source'])->setRows($rows)->render();

        if ($footnote) {
            $output->writeln('~ estimated: no scheduler state found');
        }

        return Command::SUCCESS;
    }

    /**
     * The moment all intervals are counted from, or null when there is no state. Only reads.
     */
    private function intervalStart(DateTimeImmutable $now): ?DateTimeImmutable
    {
        $namespace = $this->config->cacheNamespace();
        $storage   = ($this->storage)();

        if ($storage instanceof FilesystemStorage && ! $storage->hasNamespace($namespace)) {
            return null;
        }

        $item = $storage->cache($namespace)->getItem(Scheduler::NAME);
        if (! $item->isHit()) {
            return null;
        }

        // The checkpoint saves what it loads, so it gets a copy.
        $copy = new ArrayAdapter();
        $copy->save($copy->getItem(Scheduler::NAME)->set($item->get()));
        $checkpoint = new Checkpoint(Scheduler::NAME, null, $copy);
        $checkpoint->acquire($now);

        return $checkpoint->from();
    }

    private function nextRun(Task $task, DateTimeImmutable $now, ?DateTimeImmutable $start, bool $estimated): string
    {
        if (null !== $task->cron) {
            return CronExpressionTrigger::fromSpec($task->cron, null, $now->getTimezone())->getNextRunDate($now)?->format(self::FORMAT) ?? '-';
        }

        // Symfony's trigger ends in the year 3000, and warns or throws on an interval too long for a date.
        if (! $start instanceof DateTimeImmutable || $task->every > self::MAX_INTERVAL) {
            return '-';
        }

        $next = (new PeriodicalTrigger((int) $task->every, $start))->getNextRunDate($now);

        return $next instanceof DateTimeImmutable ? ($estimated ? '~' : '') . $next->setTimezone($now->getTimezone())->format(self::FORMAT) : '-';
    }
}
