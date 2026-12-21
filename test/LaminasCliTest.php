<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use const PHP_BINARY;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

use function copy;
use function dirname;
use function file_put_contents;
use function mkdir;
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

    private function runSchedule(): int
    {
        // From another directory than the project root, as a cron job would be.
        $process = new Process([PHP_BINARY, $this->project . '/vendor/bin/laminas', 'schedule:run'], '/');
        $process->run();

        return $process->getExitCode() ?? -1;
    }
}
