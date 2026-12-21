<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use PHPUnit\Framework\TestCase;
use Sirix\Mezzio\Scheduler\StateCache;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

final class StateCacheTest extends TestCase
{
    use TemporaryDirectory;

    public function testItStoresAndDeletes(): void
    {
        $dir     = $this->temporaryPath('state-cache');
        $adapter = new FilesystemAdapter('state-cache-test', 0, $dir);
        $cache   = new StateCache($adapter, 'dir');

        self::assertSame(1, $cache->get('k', static fn (): int => 1));
        self::assertTrue($cache->delete('k'));
        self::assertFalse($adapter->hasItem('k'));

        $this->removeTree($dir);
    }
}
