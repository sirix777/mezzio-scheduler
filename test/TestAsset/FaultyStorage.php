<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\TestAsset;

use Sirix\Mezzio\Scheduler\Storage\FilesystemStorage;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

/**
 * The filesystem state with faulty locks.
 */
final readonly class FaultyStorage implements StorageInterface
{
    public function __construct(private FaultyStore $store, private FilesystemStorage $storage, private ?FaultyCache $cache = null) {}

    public function lockStore(): FaultyStore
    {
        return $this->store;
    }

    public function cache(string $namespace): FilesystemAdapter
    {
        return $this->cache ?? $this->storage->cache($namespace);
    }
}
