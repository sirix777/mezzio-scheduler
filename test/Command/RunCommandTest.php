<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\Command;

use const PHP_BINARY;

use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\Command\RunCommand;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use SirixTest\Mezzio\Scheduler\TemporaryDirectory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

use function array_combine;
use function array_keys;
use function file_get_contents;

final class RunCommandTest extends TestCase
{
    use TemporaryDirectory;

    private string $dir;

    private MockClock $clock;

    protected function setUp(): void
    {
        $this->dir   = $this->temporaryPath('scheduler-run');
        $this->clock = new MockClock('2026-12-21 10:00:01', 'UTC');
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
        $this->removeTree($this->dir . '-marker');
    }

    public function testItExitsWithZeroWhenAllTasksSucceed(): void
    {
        $factory = $this->factory([
            'a' => ['ok'],
            'b' => ['ok'],
        ]);

        self::assertSame(0, $this->execute($factory, due: true));
    }

    public function testItExitsWithOneAndStillFinishesTheOtherTask(): void
    {
        $factory = $this->factory([
            'a' => ['fail'],
            'b' => ['sleep', $this->dir . '-marker'],
        ]);

        self::assertSame(1, $this->execute($factory, due: true));
        self::assertSame('done', file_get_contents($this->dir . '-marker'));
    }

    public function testASkippedRunIsNotAFailure(): void
    {
        $factory = $this->factory([
            'a' => ['sleep', $this->dir . '-marker'],
        ]);
        $this->execute($factory, due: false);
        $this->clock->modify('10:01:01');
        $running = $factory->create(new BufferedOutput());
        $running->startDue();
        $running->release();
        $this->clock->modify('10:02:01');

        try {
            self::assertSame(0, $this->execute($factory, due: false));
        } finally {
            $running->wait();
        }
    }

    public function testItExitsWithZeroWithoutTasks(): void
    {
        self::assertSame(0, $this->execute($this->factory([]), due: true));
    }

    public function testItThrowsOnAnInvalidConfig(): void
    {
        $factory = $this->factory([], 'Mars/Base');

        try {
            $this->execute($factory, due: false);
            self::fail('Expected an exception.');
        } catch (SchedulerException) {
            self::assertDirectoryDoesNotExist($this->dir);
        }
    }

    public function testItIsNamedForLazyLoading(): void
    {
        $command = new RunCommand($this->factory([]));

        self::assertSame('schedule:run', $command->getName());
        self::assertNotSame('', $command->getDescription());
    }

    /**
     * @param bool $due whether a first call is made so that the next one finds the tasks due
     */
    private function execute(SchedulerFactory $factory, bool $due): int
    {
        $tester = new CommandTester(new RunCommand($factory));
        if ($due) {
            $tester->execute([]);
            $this->clock->modify('10:01:01');
        }

        return $tester->execute([]);
    }

    /**
     * @param array<string, list<string>> $tasks command name to arguments
     */
    private function factory(array $tasks, string $timezone = 'UTC'): SchedulerFactory
    {
        $entries = [];
        foreach ($tasks as $name => $arguments) {
            $entries[$name] = [
                'cron'      => '* * * * *',
                'arguments' => $arguments,
            ];
        }

        return new SchedulerFactory(
            new SchedulerConfig([
                'scheduler'   => [
                    'state_dir' => $this->dir,
                    'timezone'  => $timezone,
                    'tasks'     => $entries,
                ],
                'laminas-cli' => [
                    'commands' => array_combine(array_keys($tasks), array_keys($tasks)),
                ],
            ]),
            null,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/../Fixture/console.php'],
        );
    }
}
