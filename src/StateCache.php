<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use Psr\Cache\CacheItemPoolInterface;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Symfony\Contracts\Cache\CacheInterface;

use function sprintf;

/**
 * symfony/scheduler before 8.2 ignores a failed write of its checkpoint, so every call would be a first call and
 * nothing would ever run. This writes the state back when it reads it and fails loudly instead.
 *
 * @internal
 */
final readonly class StateCache implements CacheInterface
{
    public function __construct(private CacheInterface&CacheItemPoolInterface $pool, private string $storage) {}

    /**
     * @param null|array<string, mixed> $metadata
     *
     * @param-out null|array<mixed> $metadata
     */
    public function get(string $key, callable $callback, ?float $beta = null, ?array &$metadata = null): mixed
    {
        $value = $this->pool->get($key, $callback, $beta, $metadata);

        // Saving what was just read proves the state is writable before the scheduler starts anything.
        if (! $this->pool->save($this->pool->getItem($key)->set($value))) {
            throw new SchedulerException(sprintf('Scheduler state cannot be saved in "%s".', $this->storage));
        }

        return $value;
    }

    public function delete(string $key): bool
    {
        return $this->pool->delete($key);
    }
}
