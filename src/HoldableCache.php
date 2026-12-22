<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * Symfony's generator saves a task as done when its loop is left, also for a task that was not started. Holding the
 * cache keeps that position from ever being stored, so no later write is needed to take it back.
 *
 * @internal
 */
final class HoldableCache implements CacheInterface
{
    public bool $held = false;

    public function __construct(private readonly CacheInterface $cache) {}

    /**
     * @param null|array<string, mixed> $metadata
     *
     * @param-out null|array<mixed> $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        // A held write goes to a cache that is thrown away.
        return ($this->held ? new ArrayAdapter() : $this->cache)->get($key, $callback, $beta, $metadata);
    }

    public function delete(string $key): bool
    {
        return $this->cache->delete($key);
    }
}
