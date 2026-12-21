<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use const PHP_BINARY;

use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Sirix\Mezzio\Scheduler\Scheduler;
use Sirix\Mezzio\Scheduler\TaskRunner;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

final class SchedulerTest extends TestCase
{
    public function testItDelegatesToTheRunner(): void
    {
        $locks     = new LockFactory(new InMemoryStore());
        $runner    = new TaskRunner([PHP_BINARY, __DIR__ . '/Fixture/console.php'], $locks, new NullLogger(), new BufferedOutput());
        $lock      = $locks->createLock('schedule', null);
        $scheduler = new Scheduler([], new DateTimeZone('UTC'), $runner, new ArrayAdapter(), $lock, new MockClock(), new NullLogger());
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        self::assertFalse($scheduler->poll());
        self::assertFalse($scheduler->hasFailures());
    }
}
