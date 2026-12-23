<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use const PHP_BINARY;
use const SIGTERM;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function copy;
use function dirname;
use function file_put_contents;
use function is_file;
use function mkdir;
use function str_contains;
use function symlink;
use function usleep;
use function var_export;

final class LaminasCliTest extends TestCase
{
    use TemporaryDirectory;

    private string $project;

    protected function setUp(): void
    {
        $this->project = $this->temporaryPath('scheduler-project');
        $package       = dirname(__DIR__);
        $cli           = $this->project . '/vendor/laminas/laminas-cli/bin';
        mkdir($cli, 0o777, true);
        mkdir($this->project . '/config');
        mkdir($this->project . '/vendor/bin');
        copy($package . '/vendor/laminas/laminas-cli/bin/laminas', $cli . '/laminas');
        // Composer links vendor/bin/laminas to the real script; a symlink behaves the same way.
        symlink($cli . '/laminas', $this->project . '/vendor/bin/laminas');
        file_put_contents($this->project . '/vendor/autoload.php', '<?php require ' . var_export($package . '/vendor/autoload.php', true) . ';');
        file_put_contents($this->project . '/config/container.php', <<<'PHP'
            <?php

            use Laminas\ServiceManager\ServiceManager;
            use Sirix\Mezzio\Scheduler\ConfigProvider;

            $config = (new ConfigProvider())();
            $config['laminas-cli']['commands']['touch'] = SirixTest\Mezzio\Scheduler\TestAsset\TouchCommand::class;
            $config['scheduler'] = ['state_dir' => __DIR__ . '/../state', 'tasks' => ['touch' => ['every' => 1, 'arguments' => [__DIR__ . '/../marker']]]];
            $container = new ServiceManager($config['dependencies']);
            $container->setService('config', $config);

            return $container;
            PHP);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->project);
    }

    public function testItRunsTasksThroughTheRealConsole(): void
    {
        self::assertSame(0, $this->runSchedule());
        self::assertFileDoesNotExist($this->project . '/marker');
        usleep(1_100_000);
        self::assertSame(0, $this->runSchedule());
        self::assertFileExists($this->project . '/marker');
    }

    public function testItListsAnIntervalFromTheStoredState(): void
    {
        $list = new Process([PHP_BINARY, $this->project . '/vendor/bin/laminas', 'schedule:list'], '/');

        self::assertStringContainsString('~ estimated', $list->mustRun()->getOutput());
        self::assertDirectoryDoesNotExist($this->project . '/state');
        self::assertSame(0, $this->runSchedule());
        self::assertMatchesRegularExpression('/\| \d{4}-\d\d-\d\d \d\d:\d\d:\d\d /', $list->mustRun()->getOutput());
    }

    public function testItWorksUntilItIsStopped(): void
    {
        $process = new Process([PHP_BINARY, $this->project . '/vendor/bin/laminas', 'schedule:work'], '/', null, null, 20);
        $process->start();

        try {
            for ($i = 0; $i < 150 && ! is_file($this->project . '/marker'); ++$i) {
                usleep(100_000);
            }

            self::assertFileExists($this->project . '/marker');
            $process->signal(SIGTERM);
            $process->wait();
        } finally {
            $process->stop(0);
        }

        self::assertSame(0, $process->getExitCode());
    }

    public function testItStopsWhenAContainerAliasSchedulesTheWorker(): void
    {
        // The config check cannot see through the alias; the nested worker itself has to refuse.
        file_put_contents($this->project . '/config/container.php', <<<'PHP'
            <?php

            use Laminas\ServiceManager\ServiceManager;
            use Sirix\Mezzio\Scheduler\Command\WorkCommand;
            use Sirix\Mezzio\Scheduler\ConfigProvider;

            $config = (new ConfigProvider())();
            $config['dependencies']['aliases']['worker.service'] = WorkCommand::class;
            $config['laminas-cli']['commands']['nested:work'] = 'worker.service';
            $config['scheduler'] = ['state_dir' => __DIR__ . '/../state', 'tasks' => ['nested:work' => ['every' => 1]]];
            $container = new ServiceManager($config['dependencies']);
            $container->setService('config', $config);

            return $container;
            PHP);
        $process = new Process([PHP_BINARY, $this->project . '/vendor/bin/laminas', 'schedule:work'], '/', null, null, 15);
        $process->start();

        try {
            // Waits for the refusal itself: deprecation notices can come long before the task runs.
            for ($i = 0; $i < 100 && ! str_contains($process->getOutput() . $process->getErrorOutput(), 'cannot start the scheduler'); ++$i) {
                usleep(100_000);
            }

            $process->signal(SIGTERM);
            $process->wait();
        } finally {
            $process->stop(0);
        }

        self::assertSame(0, $process->getExitCode());
        self::assertStringContainsString('"nested:work" cannot start the scheduler', $process->getOutput() . $process->getErrorOutput());
    }

    private function runSchedule(): int
    {
        // From another directory than the project root, as a cron job would be.
        $process = new Process([PHP_BINARY, $this->project . '/vendor/bin/laminas', 'schedule:run'], '/');
        $process->run();

        return $process->getExitCode() ?? -1;
    }
}
