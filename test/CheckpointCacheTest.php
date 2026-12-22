<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\CheckpointCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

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
}
