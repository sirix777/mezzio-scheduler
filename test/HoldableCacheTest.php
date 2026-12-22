<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\HoldableCache;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class HoldableCacheTest extends TestCase
{
    public function testItStoresNothingWhileHeld(): void
    {
        $adapter     = new ArrayAdapter();
        $cache       = new HoldableCache($adapter);
        $cache->held = true;

        self::assertSame(1, $cache->get('k', static fn (): int => 1));
        self::assertFalse($adapter->hasItem('k'));
    }

    public function testItDelegatesWhenNotHeld(): void
    {
        $adapter = new ArrayAdapter();
        $cache   = new HoldableCache($adapter);

        $cache->get('k', static fn (): int => 1);
        self::assertTrue($adapter->hasItem('k'));
        self::assertTrue($cache->delete('k'));
        self::assertFalse($adapter->hasItem('k'));
    }
}
