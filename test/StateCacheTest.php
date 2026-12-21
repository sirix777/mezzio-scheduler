<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler;

use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Sirix\Mezzio\Scheduler\StateCache;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

use function rmdir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class StateCacheTest extends TestCase
{
    public function testItStoresAndDeletes(): void
    {
        $dir     = sys_get_temp_dir() . '/' . uniqid('state-cache-', true);
        $adapter = new FilesystemAdapter('state-cache-test', 0, $dir);
        $cache   = new StateCache($adapter, 'dir');

        self::assertSame(1, $cache->get('k', static fn (): int => 1));
        self::assertTrue($cache->delete('k'));
        self::assertFalse($adapter->hasItem('k'));

        $items = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($dir);
    }
}
