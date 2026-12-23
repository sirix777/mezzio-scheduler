<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\Command;

use const PHP_BINARY;
use const PHP_INT_MAX;

use Closure;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Sirix\Mezzio\Scheduler\Command\ListCommand;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
use SirixTest\Mezzio\Scheduler\TemporaryDirectory;
use SirixTest\Mezzio\Scheduler\TestAsset\CountingLogger;
use SirixTest\Mezzio\Scheduler\TestAsset\PruneCommand;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

use function chmod;
use function clearstatcache;
use function filemtime;
use function glob;
use function mkdir;
use function posix_geteuid;
use function preg_replace;
use function scandir;
use function touch;
use function unlink;

final class ListCommandTest extends TestCase
{
    use TemporaryDirectory;

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = $this->temporaryPath('scheduler-list');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
    }

    public function testItListsTasksWithTheirNextRun(): void
    {
        $output = $this->execute([
            'scheduler'   => [
                'state_dir' => $this->dir,
                'tasks'     => [
                    'heartbeat' => [
                        'every' => 3600,
                    ],
                ],
            ],
            'laminas-cli' => [
                'commands' => [
                    'events:prune' => PruneCommand::class,
                    'heartbeat'    => 'heartbeat',
                ],
            ],
        ]);

        self::assertStringContainsString('| events:prune | 0 3 * * * | --days 30 | 2026-12-22 03:00:00 UTC | attribute |', $output);
        self::assertStringContainsString('| heartbeat | every 3600 s | | ~2026-12-21 11:00:00 UTC | config |', $output);
        self::assertStringContainsString('~ estimated: no scheduler state found', $output);
        self::assertDirectoryDoesNotExist($this->dir);
    }

    public function testItShowsTheNextRunInTheConfiguredTimezone(): void
    {
        $output = $this->execute([
            'scheduler'   => [
                'timezone' => 'Europe/Riga',
            ],
            'laminas-cli' => [
                'commands' => [
                    'events:prune' => PruneCommand::class,
                ],
            ],
        ]);

        self::assertStringContainsString('2026-12-22 03:00:00 EET', $output);
    }

    #[TestWith(['12:30:00', 'UTC', '2026-12-21 13:00:00 UTC'])]
    #[TestWith(['12:30:00', 'Europe/Riga', '2026-12-21 15:00:00 EET'])]
    #[TestWith(['13:00:00', 'UTC', '2026-12-21 14:00:00 UTC'])]
    public function testItCountsAnIntervalFromTheStoredStart(string $now, string $timezone, string $expected): void
    {
        $config = $this->intervalConfig($timezone);
        $this->startScheduler($config, new MockClock('2026-12-21 10:00:00', 'UTC'));

        // Twice: the first call must not move the start.
        foreach ([1, 2] as $ignored) {
            $output = $this->execute($config, '2026-12-21 ' . $now);

            self::assertStringContainsString('| ' . $expected . ' |', $output);
            self::assertStringNotContainsString('estimated', $output);
        }
    }

    public function testTheSchedulerStartsTheTaskAtTheShownTime(): void
    {
        $config = $this->intervalConfig();
        $clock  = new MockClock('2026-12-21 10:00:00', 'UTC');
        $this->startScheduler($config, $clock);
        self::assertStringContainsString('| 2026-12-21 11:00:00 UTC |', $this->execute($config, '2026-12-21 10:20:00'));

        $clock->modify('10:59:59');
        self::assertSame(0, $this->startScheduler($config, $clock));
        $clock->modify('11:00:00');
        self::assertSame(1, $this->startScheduler($config, $clock));
    }

    public function testItLeavesAnEmptyStateDirectoryEmpty(): void
    {
        // A directory created here by another user would be closed to the scheduler.
        mkdir($this->dir);

        self::assertStringContainsString('| ~2026-12-21 11:00:00 UTC |', $this->execute($this->intervalConfig()));
        self::assertSame(['.', '..'], scandir($this->dir));
    }

    public function testACacheWithoutACheckpointGivesAnEstimate(): void
    {
        $config = $this->intervalConfig();
        (new FilesystemStorage(new SchedulerConfig($config)))->cache('scheduler');

        self::assertStringContainsString('| ~2026-12-21 11:00:00 UTC |', $this->execute($config));
    }

    public function testAFailingStorageIsAWarning(): void
    {
        $config                                               = $this->intervalConfig();
        $config['laminas-cli']['commands']['events:prune']    = PruneCommand::class;

        $tester = $this->tester($config, storage: static fn () => throw new RuntimeException('no <info>storage</info>'));
        self::assertSame(0, $tester->execute([], [
            'capture_stderr_separately' => true,
        ]));

        $output = $this->normalize($tester->getDisplay());
        self::assertStringContainsString('| every 3600 s | | - | config |', $output);
        self::assertStringContainsString('| 2026-12-22 03:00:00 UTC |', $output);
        self::assertStringNotContainsString('estimated', $output);
        self::assertStringContainsString('no <info>storage</info>', $tester->getErrorOutput());
    }

    public function testAStateDirectoryThatCannotBeUsedIsAWarning(): void
    {
        touch($this->dir);

        try {
            $output = $this->execute($this->intervalConfig());
        } finally {
            unlink($this->dir);
        }

        self::assertStringContainsString('| every 3600 s | | - | config |', $output);
        self::assertStringContainsString($this->dir, $output);
    }

    #[TestWith([0o555, '/missing/state', 'cannot be created'])]
    #[TestWith([0o666, '/missing/state', 'cannot be created'])]
    #[TestWith([0o555, '', 'is not writable'])]
    #[TestWith([0o666, '', 'is not writable'])]
    public function testAClosedDirectoryIsAWarning(int $mode, string $path, string $reason): void
    {
        if (0 === posix_geteuid()) {
            self::markTestSkipped('Root ignores file modes.');
        }

        mkdir($this->dir);
        chmod($this->dir, $mode);
        $config                           = $this->intervalConfig();
        $config['scheduler']['state_dir'] = $this->dir . $path;

        $output = $this->execute($config);

        self::assertStringContainsString('| every 3600 s | | - | config |', $output);
        self::assertStringContainsString($reason, $output);
    }

    #[TestWith([32_000_000_000])]
    #[TestWith([40_000_000_000])]
    #[TestWith([PHP_INT_MAX])]
    public function testAnIntervalWithoutARepresentableRunHasNoTime(int $every): void
    {
        $config                                             = $this->intervalConfig();
        $config['scheduler']['tasks']['heartbeat']['every'] = $every;

        foreach ([false, true] as $withState) {
            if ($withState) {
                $this->startScheduler($this->intervalConfig(), new MockClock('2026-12-21 10:00:00', 'UTC'));
            }

            $output = $this->execute($config);

            self::assertStringContainsString('| every ' . $every . ' s | | - | config |', $output);
            self::assertStringNotContainsString('~', $output);
        }
    }

    public function testItDoesNotWriteTheStateItReads(): void
    {
        $config = $this->intervalConfig();
        $this->startScheduler($config, new MockClock('2026-12-21 10:00:00', 'UTC'));
        $files = glob($this->dir . '/scheduler/*/*/*') ?: [];
        self::assertCount(1, $files);
        // Any save would set another time.
        touch($files[0], 1_000_000_000);

        self::assertStringContainsString('| 2026-12-21 11:00:00 UTC |', $this->execute($config));

        clearstatcache();
        self::assertSame(1_000_000_000, filemtime($files[0]));
    }

    public function testADamagedStateIsAWarning(): void
    {
        $config = $this->intervalConfig();
        $cache  = (new FilesystemStorage(new SchedulerConfig($config)))->cache('scheduler');
        $cache->save($cache->getItem('scheduler')->set('damaged'));

        self::assertStringContainsString('| every 3600 s | | - | config |', $this->execute($config));
    }

    public function testCronTasksDoNotNeedTheStorage(): void
    {
        $tester = $this->tester([
            'laminas-cli' => [
                'commands' => [
                    'events:prune' => PruneCommand::class,
                ],
            ],
        ], storage: static fn () => self::fail('The storage was built.'));
        $tester->execute([]);

        self::assertStringNotContainsString('storage', $tester->getDisplay());
    }

    public function testItSaysWhenThereAreNoTasks(): void
    {
        self::assertStringContainsString('No scheduled tasks.', $this->execute([]));
    }

    /**
     * @param array<string, mixed> $scheduler
     */
    #[TestWith([[
        'state_dir' => [],
    ]])]
    #[TestWith([[
        'timezone' => 'Mars/Base',
    ]])]
    public function testItRejectsConfigurationTheSchedulerWouldReject(array $scheduler): void
    {
        $this->expectException(SchedulerException::class);

        $this->execute([
            'scheduler' => $scheduler,
        ]);
    }

    public function testItIsNamedForLazyLoading(): void
    {
        $command = new ListCommand(new SchedulerConfig([]), new MockClock(), static fn () => self::fail('The storage was built.'));

        self::assertSame('schedule:list', $command->getName());
        self::assertNotSame('', $command->getDescription());
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function intervalConfig(string $timezone = 'UTC'): array
    {
        return [
            'scheduler'   => [
                'state_dir' => $this->dir,
                'timezone'  => $timezone,
                'tasks'     => [
                    'heartbeat' => [
                        'every' => 3600,
                    ],
                ],
            ],
            'laminas-cli' => [
                'commands' => [
                    'heartbeat' => 'heartbeat',
                ],
            ],
        ];
    }

    /**
     * @param array<string, mixed> $config
     */
    private function startScheduler(array $config, MockClock $clock): int
    {
        $config    = new SchedulerConfig($config);
        $logger    = new CountingLogger();
        $scheduler = (new SchedulerFactory(
            $config,
            $logger,
            $clock,
            [PHP_BINARY, __DIR__ . '/../Fixture/console.php'],
            static fn (): StorageInterface => new FilesystemStorage($config),
        ))->create(new BufferedOutput());
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        return $logger->count('started');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function execute(array $config, string $now = '2026-12-21 10:00:00'): string
    {
        $tester = $this->tester($config, $now);
        $tester->execute([]);

        return $this->normalize($tester->getDisplay());
    }

    /**
     * @param array<string, mixed>             $config
     * @param null|Closure(): StorageInterface $storage
     */
    private function tester(array $config, string $now = '2026-12-21 10:00:00', ?Closure $storage = null): CommandTester
    {
        $config = new SchedulerConfig($config);

        return new CommandTester(new ListCommand(
            $config,
            new MockClock($now, 'UTC'),
            $storage ?? static fn (): StorageInterface => new FilesystemStorage($config),
        ));
    }

    private function normalize(string $output): string
    {
        // Column padding depends on the longest cell.
        return (string) preg_replace('/ +/', ' ', $output);
    }
}
