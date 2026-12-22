<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\Storage;

use const PHP_BINARY;

use Closure;
use Laminas\ServiceManager\ServiceManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Redis;
use RuntimeException;
use Sirix\Mezzio\Scheduler\Command\ListCommand;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Sirix\Mezzio\Scheduler\SchedulerFactory;
use Sirix\Mezzio\Scheduler\Storage\RedisStorage;
use Sirix\Mezzio\Scheduler\Storage\RedisStorageFactory;
use Sirix\Mezzio\Scheduler\Task;
use Sirix\Mezzio\Scheduler\TaskRunner;
use SirixTest\Mezzio\Scheduler\TemporaryDirectory;
use SirixTest\Mezzio\Scheduler\TestAsset\CountingLogger;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Lock\LockFactory;

use function bin2hex;
use function extension_loaded;
use function file_put_contents;
use function getenv;
use function microtime;
use function mkdir;
use function parse_url;
use function random_bytes;
use function usleep;

final class RedisStorageTest extends TestCase
{
    use TemporaryDirectory;

    private string $dir;

    private string $prefix;

    private MockClock $clock;

    private CountingLogger $logger;

    protected function setUp(): void
    {
        $this->dir    = $this->temporaryPath('scheduler-redis');
        $this->prefix = 'test-' . bin2hex(random_bytes(6));
        $this->clock  = new MockClock('2026-12-21 10:00:01', 'UTC');
        $this->logger = new CountingLogger();
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->dir);
    }

    public function testItRequiresAClientAndAPrefix(): void
    {
        foreach ([
            'storage_client' => [
                'prefix' => 'app',
            ],
            'prefix'         => [
                'storage_client' => 'redis',
            ],
        ] as $missing => $section) {
            $storage = new RedisStorage(new SchedulerConfig([
                'scheduler' => $section,
            ]), static fn (): Client => new Client());

            try {
                $storage->lockStore();
                self::fail('Expected an exception.');
            } catch (SchedulerException $exception) {
                self::assertStringContainsString('scheduler.' . $missing, $exception->getMessage());
            }
        }
    }

    public function testItRejectsAServiceThatIsNotARedisClient(): void
    {
        $services = [
            static fn (): object => new stdClass(),
            static fn () => throw new RuntimeException('unknown service'),
        ];

        foreach ($services as $client) {
            $storage = $this->storage($this->prefix, $client(...));
            foreach ([
                $storage->lockStore(...),
                static fn (): object => $storage->cache('scheduler'),
            ] as $use) {
                try {
                    $use();
                    self::fail('Expected an exception.');
                } catch (SchedulerException $exception) {
                    self::assertStringContainsString('"redis"', $exception->getMessage());
                }
            }
        }
    }

    public function testItDoesNotAskForTheClientUntilUsed(): void
    {
        $container = new ServiceManager([
            'factories' => [
                'redis' => static fn () => self::fail('The client must not be built.'),
            ],
        ]);
        $container->setService(SchedulerConfig::class, new SchedulerConfig([]));

        self::assertNotEmpty([(new RedisStorageFactory())($container)]);
    }

    public function testItAsksForTheClientOnce(): void
    {
        $calls   = 0;
        $storage = $this->storage($this->prefix, static function() use (&$calls): Client {
            ++$calls;

            return new Client();
        });
        $storage->lockStore();
        $storage->cache('scheduler');

        self::assertSame(1, $calls);
    }

    #[DataProvider('provideClients')]
    public function testTwoSchedulersShareTheCheckpoint(string $kind): void
    {
        $first  = $this->factory($this->client($kind), $this->prefix);
        $second = $this->factory($this->client($kind), $this->prefix);
        $this->call($first);
        $this->clock->modify('10:01:01');

        self::assertSame(1, $this->call($first));
        self::assertSame(0, $this->call($second));
    }

    #[DataProvider('provideClients')]
    public function testTheListReadsTheStartOfIntervals(string $kind): void
    {
        $client = $this->client($kind);
        $this->call($this->factory($client, $this->prefix));
        $config = new SchedulerConfig([
            'scheduler'   => [
                'storage_client' => 'redis',
                'prefix'         => $this->prefix,
                'timezone'       => 'UTC',
                'tasks'          => [
                    't' => [
                        'every' => 3600,
                    ],
                ],
            ],
            'laminas-cli' => [
                'commands' => [
                    't' => 't',
                ],
            ],
        ]);
        $this->clock->modify('12:30:00');
        $tester = new CommandTester(new ListCommand(
            $config,
            $this->clock,
            static fn (): RedisStorage => new RedisStorage($config, static fn (): object => $client),
        ));
        $tester->execute([]);

        self::assertStringContainsString(' 2026-12-21 13:00:01 UTC ', $tester->getDisplay());
    }

    #[DataProvider('provideClients')]
    public function testPrefixesAreIsolated(string $kind): void
    {
        $first  = $this->factory($this->client($kind), $this->prefix . '.a');
        $second = $this->factory($this->client($kind), $this->prefix . '.b');
        $holder = $first->create(new BufferedOutput());
        $holder->startDue();
        // Would start nothing if the lock of the first one were in the way.
        $this->call($second);
        $this->clock->modify('10:01:01');

        self::assertSame(1, $this->call($second));
        $holder->startDue();
        $holder->release();
        $holder->wait();
        self::assertSame(2, $this->logger->count('started'));
    }

    #[DataProvider('provideClients')]
    public function testARunningTaskKeepsItsLockPastTheTtl(string $kind): void
    {
        $this->assertTheLockOutlivesItsTtl($this->client($kind));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideClients(): iterable
    {
        yield 'predis' => ['predis'];

        yield 'ext-redis' => ['redis'];
    }

    public function testItWorksWithASerializerAndClientPrefix(): void
    {
        $client = $this->client('redis');
        self::assertInstanceOf(Redis::class, $client);
        $client->setOption(Redis::OPT_SERIALIZER, Redis::SERIALIZER_PHP);
        $client->setOption(Redis::OPT_PREFIX, 'client:');

        $factory = $this->factory($client, $this->prefix);
        $this->call($factory);
        $this->clock->modify('10:01:01');
        self::assertSame(1, $this->call($factory));
        self::assertSame(0, $this->call($factory));

        $this->assertTheLockOutlivesItsTtl($client);
    }

    public function testAnUnreachableServerStartsNothing(): void
    {
        $scheduler = $this->factory(new Client('tcp://127.0.0.1:1'), $this->prefix)->create(new BufferedOutput());

        try {
            $scheduler->startDue();
            self::fail('Expected an exception.');
        } catch (SchedulerException) {
            $scheduler->release();
            self::assertSame(0, $this->logger->count('started'));
        }
    }

    private function assertTheLockOutlivesItsTtl(object $client): void
    {
        @mkdir($this->dir);
        $runner = fn (): TaskRunner => new TaskRunner(
            [PHP_BINARY, __DIR__ . '/../Fixture/console.php'],
            new LockFactory($this->storage($this->prefix, static fn (): object => $client)->lockStore()),
            $this->logger,
            new BufferedOutput(),
            $this->prefix . ':task.',
            1.0,
            0.2,
        );
        $holder = $runner();
        // Takes about a second; polled longer than the ttl before anyone else tries.
        $holder->start(new Task('long', null, 60, ['meet', $this->dir . '/a', $this->dir . '/b'], 'config'));
        $until = microtime(true) + 2.0;
        while (microtime(true) < $until) {
            $holder->poll();
            usleep(50_000);
        }

        $runner()->start(new Task('long', null, 60, ['ok'], 'config'));
        file_put_contents($this->dir . '/b', '');
        $holder->wait();

        self::assertSame(1, $this->logger->count('skipped'));
    }

    private function client(string $kind): object
    {
        $url = getenv('REDIS_URL');
        if (false === $url) {
            self::markTestSkipped('REDIS_URL is not set.');
        }

        if ('predis' === $kind) {
            return new Client($url);
        }

        if (! extension_loaded('redis')) {
            self::markTestSkipped('ext-redis is not loaded.');
        }

        $parts = parse_url($url);
        $redis = new Redis();
        $redis->connect($parts['host'] ?? '127.0.0.1', $parts['port'] ?? 6379);

        return $redis;
    }

    private function storage(string $prefix, Closure $client): RedisStorage
    {
        return new RedisStorage(new SchedulerConfig([
            'scheduler' => [
                'storage_client' => 'redis',
                'prefix'         => $prefix,
            ],
        ]), $client);
    }

    private function factory(object $client, string $prefix): SchedulerFactory
    {
        $config = new SchedulerConfig([
            'scheduler'   => [
                'storage_client' => 'redis',
                'prefix'         => $prefix,
                'state_dir'      => $this->dir,
                'tasks'          => [
                    't' => [
                        'cron'      => '* * * * *',
                        'arguments' => ['ok'],
                    ],
                ],
            ],
            'laminas-cli' => [
                'commands' => [
                    't' => 't',
                ],
            ],
        ]);

        return new SchedulerFactory(
            $config,
            $this->logger,
            $this->clock,
            [PHP_BINARY, __DIR__ . '/../Fixture/console.php'],
            static fn (): RedisStorage => new RedisStorage($config, static fn (): object => $client),
        );
    }

    private function call(SchedulerFactory $factory): int
    {
        $before    = $this->logger->count('started');
        $scheduler = $factory->create(new BufferedOutput());
        $scheduler->startDue();
        $scheduler->release();
        $scheduler->wait();

        return $this->logger->count('started') - $before;
    }
}
