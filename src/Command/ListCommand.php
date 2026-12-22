<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use DateTimeZone;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\Task;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

use function implode;
use function sprintf;

/**
 * @internal
 */
#[AsCommand(name: 'schedule:list', description: 'List the scheduled tasks and when the cron ones run next')]
final class ListCommand extends Command
{
    public function __construct(private readonly SchedulerConfig $config, private readonly ClockInterface $clock)
    {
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

        $rows = [];

        foreach ($tasks as $task) {
            $rows[] = [
                $task->name,
                $task->cron ?? sprintf('every %d s', $task->every),
                implode(' ', $task->arguments),
                $this->nextRun($task, $timezone),
                $task->source,
            ];
        }

        (new Table($output))->setHeaders(['Command', 'Schedule', 'Arguments', 'Next run', 'Source'])->setRows($rows)->render();

        return Command::SUCCESS;
    }

    private function nextRun(Task $task, DateTimeZone $timezone): string
    {
        // An interval depends on the stored state, which this command does not read.
        if (null === $task->cron) {
            return '-';
        }

        return CronExpressionTrigger::fromSpec($task->cron, null, $timezone)
            ->getNextRunDate($this->clock->now()->setTimezone($timezone))
            ?->format('Y-m-d H:i:s T') ?? '-'
        ;
    }
}
