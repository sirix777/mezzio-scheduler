<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\TestAsset;

use Sirix\Mezzio\Scheduler\Attribute\Scheduled;
use Symfony\Component\Console\Command\Command;

#[Scheduled(cron: '0 3 * * *', every: 60)]
final class BothFieldsCommand extends Command {}
