<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\TestAsset;

use LogicException;
use Sirix\Mezzio\Scheduler\Attribute\Scheduled;
use Symfony\Component\Console\Command\Command;

#[Scheduled(cron: '0 3 * * *', arguments: ['--a'])]
class CronCommand extends Command
{
    public function __construct()
    {
        throw new LogicException('Commands must not be instantiated while reading the configuration.');
    }
}
