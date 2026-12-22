<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Storage;

use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Where the scheduler keeps its locks and checkpoint. Implement Stringable to name the place in error messages.
 */
interface StorageInterface
{
    /**
     * The store must either hold a lock until it is released or support expiration.
     */
    public function lockStore(): PersistingStoreInterface;

    public function cache(): CacheInterface&CacheItemPoolInterface;
}
