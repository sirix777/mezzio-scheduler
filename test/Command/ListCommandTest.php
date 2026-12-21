<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\Command;

use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\Command\ListCommand;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use SirixTest\Mezzio\Scheduler\TemporaryDirectory;
use SirixTest\Mezzio\Scheduler\TestAsset\PruneCommand;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;

use function preg_replace;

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
        self::assertStringContainsString('| heartbeat | every 3600 s | | - | config |', $output);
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
        $command = new ListCommand(new SchedulerConfig([]), new MockClock());

        self::assertSame('schedule:list', $command->getName());
        self::assertNotSame('', $command->getDescription());
    }

    /**
     * @param array<string, mixed> $config
     */
    private function execute(array $config): string
    {
        $tester = new CommandTester(new ListCommand(new SchedulerConfig($config), new MockClock('2026-12-21 10:00:00', 'UTC')));
        $tester->execute([]);

        // Column padding depends on the longest cell.
        return (string) preg_replace('/ +/', ' ', $tester->getDisplay());
    }
}
