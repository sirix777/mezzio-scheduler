<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use const SIGINT;
use const SIGTERM;

use Sirix\Mezzio\Scheduler\Scheduler;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Command\SignalableCommandInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

use function usleep;

/**
 * @internal
 */
#[AsCommand(name: 'schedule:work', description: 'Start the scheduled tasks when they are due, until stopped by SIGTERM or SIGINT')]
final class WorkCommand extends Command implements SignalableCommandInterface
{
    private bool $shouldStop = false;

    public function __construct(private readonly SchedulerFactory $schedulerFactory, private readonly bool $signalsAvailable)
    {
        parent::__construct();
    }

    /**
     * @return list<int>
     */
    public function getSubscribedSignals(): array
    {
        // The signal constants exist only with ext-pcntl.
        return $this->signalsAvailable ? [SIGTERM, SIGINT] : [];
    }

    public function handleSignal(int $signal, false|int $previousExitCode = 0): false|int
    {
        $this->shouldStop = true;

        return false;
    }

    /**
     * @internal
     */
    public function work(Scheduler $scheduler): void
    {
        try {
            while (! $this->shouldStop) {
                // Reap first: a task that has ended still holds its lock until polled and would be skipped.
                $scheduler->poll();
                $scheduler->startDue(fn (): bool => $this->shouldStop);
                // A signal interrupts the sleep.
                usleep($scheduler->poll() ? 100_000 : 1_000_000);
            }
        } finally {
            // Children that did start must finish even when starting the rest failed.
            try {
                $scheduler->wait();
            } finally {
                $scheduler->release();
            }
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (! $this->signalsAvailable) {
            $output->writeln('<error>schedule:work needs ext-pcntl to stop cleanly; install it or use schedule:run from cron.</error>');

            return Command::FAILURE;
        }

        // A failed task is logged; a non-zero exit would look like a crash to the supervisor.
        $this->work($this->schedulerFactory->create($output));

        return Command::SUCCESS;
    }
}
