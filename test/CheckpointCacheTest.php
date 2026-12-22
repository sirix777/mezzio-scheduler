<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Sirix\Mezzio\Scheduler\CheckpointCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;

final class CheckpointCacheTest extends TestCase
{
    public function testItStoresNothingWhileHeld(): void
    {
        $adapter     = new ArrayAdapter();
        $cache       = new CheckpointCache($adapter);
        $cache->held = true;

        self::assertSame([1], $cache->get('k', static fn (): array => [1]));
        self::assertFalse($adapter->hasItem('k'));
    }

    public function testItDelegatesWhenNotHeld(): void
    {
        $adapter = new ArrayAdapter();
        $cache   = new CheckpointCache($adapter);

        $cache->get('k', static fn (): array => [1]);
        self::assertTrue($adapter->hasItem('k'));
        self::assertTrue($cache->delete('k'));
        self::assertFalse($adapter->hasItem('k'));
    }

    public function testItStoresTimesInUtc(): void
    {
        $cache = new CheckpointCache(new ArrayAdapter());
        $time  = new DateTimeImmutable('2026-10-25 02:30:00', new DateTimeZone('Europe/Berlin'));

        [$stored, $index] = $cache->get('k', static fn (): array => [$time, 3]);

        self::assertSame('UTC', $stored->getTimezone()->getName());
        self::assertEquals($time, $stored);
        self::assertSame(3, $index);
    }

    public function testItAcceptsACacheThatPassesAPlainPsrItem(): void
    {
        // The contract of CacheInterface promises no more than a PSR-6 item.
        $pool = new class($this->createStub(CacheItemInterface::class)) implements CacheInterface {
            public function __construct(private readonly CacheItemInterface $item) {}

            /** @param null|array<string, mixed> $metadata */
            public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
            {
                // Through a plain callable: the docblock of the contract names Symfony's item.
                return $this->call($callback);
            }

            private function call(callable $callback): mixed
            {
                $save = true;

                return $callback($this->item, $save);
            }

            public function delete(string $key): bool
            {
                return true;
            }
        };

        self::assertSame([1], (new CheckpointCache($pool))->get('k', static fn (): array => [1]));
    }
}
