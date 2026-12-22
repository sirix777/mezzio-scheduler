<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Command;

use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * @internal
 */
#[AsCommand(name: 'schedule:run', description: 'Start the scheduled tasks that are due and wait for them to finish')]
final class RunCommand extends Command
{
    public function __construct(private readonly SchedulerFactory $schedulerFactory)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $scheduler = $this->schedulerFactory->create($output);

        try {
            $scheduler->startDue();
        } finally {
            // Children that did start must finish even when starting the rest failed.
            try {
                $scheduler->release();
            } finally {
                $scheduler->wait();
            }
        }

        return $scheduler->hasFailures() ? Command::FAILURE : Command::SUCCESS;
    }
}
