<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use const PHP_BINARY;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\Scheduler;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Stringable;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;

use function array_combine;
use function array_filter;
use function array_keys;
use function count;
use function file_put_contents;
use function is_dir;
use function is_file;
use function mkdir;
use function rmdir;
use function str_ends_with;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class SchedulerFactoryTest extends TestCase
{
    private string $dir;

    /** @var list<array{string, string}> */
    private array $logs = [];

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir   = sys_get_temp_dir() . '/scheduler-state-' . uniqid('', true);
        $this->clock = new MockClock('2026-12-21 10:00:01', 'UTC');
    }

    protected function tearDown(): void
    {
        @unlink($this->dir . '-marker');
        if (is_dir($this->dir)) {
            $items = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($items as $item) {
                $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
            }

            rmdir($this->dir);
        } elseif (is_file($this->dir)) {
            unlink($this->dir);
        }
    }

    public function testItRunsNothingOnTheFirstCall(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);

        self::assertSame(0, $this->call($factory));
    }

    public function testItRunsOncePerDueTime(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:01:01');
        self::assertSame(1, $this->call($factory));

        $this->clock->modify('10:01:30');
        self::assertSame(0, $this->call($factory));
    }

    public function testItRunsOnceAfterSeveralMissedRuns(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:09:01');
        self::assertSame(1, $this->call($factory));
    }

    public function testItRunsIntervals(): void
    {
        $factory = $this->factory([
            't' => [
                'every'     => 3600,
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:59:01');
        self::assertSame(0, $this->call($factory));

        $this->clock->modify('11:00:01');
        self::assertSame(1, $this->call($factory));

        $this->clock->modify('11:01:01');
        self::assertSame(0, $this->call($factory));
    }

    public function testItUsesTheConfiguredTimezone(): void
    {
        $this->clock->modify('00:58:01');
        $factory = $this->factory([
            't' => [
                'cron'      => '0 3 * * *',
                'arguments' => ['ok'],
            ],
        ], 'Europe/Riga');
        $this->call($factory);

        $this->clock->modify('01:00:01');
        self::assertSame(1, $this->call($factory));
    }

    public function testItStartsARunOnceWithTwoSchedulers(): void
    {
        $factory = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);
        $this->clock->modify('10:01:01');

        $first  = $factory->create(new BufferedOutput());
        $second = $factory->create(new BufferedOutput());
        $first->startDue();
        $second->startDue();
        $first->release();
        $second->startDue();
        $second->release();
        $first->wait();
        $second->wait();

        self::assertSame(1, $this->started());
    }

    public function testItDoesNotBlockTheNextCallWhileATaskRuns(): void
    {
        $marker  = $this->dir . '-marker';
        $factory = $this->factory([
            's' => [
                'cron'      => '* * * * *',
                'arguments' => ['sleep', $marker],
            ],
            'o' => [
                'cron'      => '*/2 * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $this->call($factory);

        $this->clock->modify('10:01:01');
        $first = $factory->create(new BufferedOutput());
        $first->startDue();
        $first->release();
        self::assertSame(1, $this->started());

        $this->clock->modify('10:02:01');
        $second = $factory->create(new BufferedOutput());
        $second->startDue();
        $second->release();
        $second->wait();
        $first->wait();

        self::assertSame(2, $this->started());
    }

    public function testItKeepsRunningInOneInstance(): void
    {
        $factory   = $this->factory([
            't' => [
                'cron'      => '* * * * *',
                'arguments' => ['ok'],
            ],
        ]);
        $scheduler = $factory->create(new BufferedOutput());
        $scheduler->startDue();

        foreach (['10:01:01', '10:02:01', '10:03:01'] as $time) {
            $this->clock->modify($time);
            $scheduler->startDue();
            $scheduler->wait();
        }
        self::assertSame(3, $this->started());
    }

    public function testItFailsWhenTheStateDirectoryIsUnusable(): void
    {
        file_put_contents($this->dir, 'x');
        $factory = $this->factory([]);

        try {
            $factory->create(new BufferedOutput());
            self::fail('Expected an exception.');
        } catch (SchedulerException $exception) {
            self::assertStringContainsString($this->dir, $exception->getMessage());
        }
    }

    public function testItFailsWhenTheStateDirectoryIsNotWritable(): void
    {
        mkdir($this->dir, 0o555);
        $factory = $this->factory([]);

        $this->expectException(SchedulerException::class);
        $this->expectExceptionMessage($this->dir);
        $factory->create(new BufferedOutput());
    }

    public function testItValidatesTheConfigBeforeTouchingTheDisk(): void
    {
        $factory = $this->factory([], 'Mars/Base');

        try {
            $factory->create(new BufferedOutput());
            self::fail('Expected an exception.');
        } catch (SchedulerException) {
            self::assertDirectoryDoesNotExist($this->dir);
        }
    }

    public function testItFallsBackToTheConsoleLogger(): void
    {
        $output  = new BufferedOutput();
        $factory = new SchedulerFactory(
            new SchedulerConfig([
                'scheduler'   => [
                    'state_dir' => $this->dir,
                    'tasks'     => [
                        't' => [
                            'cron'      => '* * * * *',
                            'arguments' => ['fail'],
                        ],
                    ],
                ],
                'laminas-cli' => [
                    'commands' => [
                        't' => 't',
                    ],
                ],
            ]),
            null,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/Fixture/console.php'],
        );
        $factory->create($output)->startDue();
        $this->clock->modify('10:01:01');
        $scheduler = $factory->create($output);
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        self::assertTrue($scheduler->hasFailures());
        self::assertStringContainsString('Scheduled task t failed', $output->fetch());
    }

    /**
     * @param array<string, array<string, mixed>> $tasks
     */
    private function factory(array $tasks, string $timezone = 'UTC'): SchedulerFactory
    {
        $logger = new class($this->logs) extends AbstractLogger {
            /** @param list<array{string, string}> $logs */
            public function __construct(private array &$logs) {}

            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->logs[] = [(string) $level, (string) $message];
            }
        };

        return new SchedulerFactory(
            new SchedulerConfig([
                'scheduler'   => [
                    'state_dir' => $this->dir,
                    'timezone'  => $timezone,
                    'tasks'     => $tasks,
                ],
                'laminas-cli' => [
                    'commands' => array_combine(array_keys($tasks), array_keys($tasks)),
                ],
            ]),
            $logger,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/Fixture/console.php'],
        );
    }

    /**
     * A call is a new scheduler: start what is due, release the lock, wait for the children.
     *
     * @return int how many tasks were started by this call
     */
    private function call(SchedulerFactory $factory): int
    {
        $before    = $this->started();
        $scheduler = $factory->create(new BufferedOutput());
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        return $this->started() - $before;
    }

    private function started(): int
    {
        return count(array_filter($this->logs, static fn (array $log): bool => str_ends_with($log[1], ' started')));
    }
}
