<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\TestAsset;

use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;

/**
 * A filesystem cache that starts to fail after a number of writes.
 */
final class FaultyCache extends FilesystemAdapter
{
    public ?int $writesLeft = null;

    public function save(CacheItemInterface $item): bool
    {
        if (null !== $this->writesLeft && $this->writesLeft-- <= 0) {
            return false;
        }

        return parent::save($item);
    }
}
