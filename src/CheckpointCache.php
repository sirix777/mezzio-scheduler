<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Cache\CacheItemInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Cache\CacheInterface;

use function array_walk;
use function is_array;

/**
 * Corrects two things that Symfony's generator does when it saves the checkpoint.
 *
 * It saves a task as done when its loop is left, also for a task that was not started. Holding the cache keeps that
 * position from ever being stored, so no later write is needed to take it back.
 *
 * It saves local times, and Symfony 7.4.21 reads a time in the hour that clocks repeat back one hour off. They are stored
 * in UTC from the first write, so no later write is needed to correct them.
 *
 * @internal
 */
final class CheckpointCache implements CacheInterface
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
        $inUtc = static function(CacheItemInterface $item, bool &$save) use ($callback): mixed {
            $state = self::call($callback, $item, $save);

            // The state of a checkpoint is a list of times and a position.
            if (is_array($state)) {
                array_walk($state, static function(mixed &$value): void {
                    if ($value instanceof DateTimeImmutable) {
                        $value = $value->setTimezone(new DateTimeZone('UTC'));
                    }
                });
            }

            return $state;
        };

        // A held write goes to a cache that is thrown away.
        return ($this->held ? new ArrayAdapter() : $this->cache)->get($key, $inUtc, $beta, $metadata);
    }

    public function delete(string $key): bool
    {
        return $this->cache->delete($key);
    }

    /**
     * Symfony's docblock names its own item, but a custom cache may pass any PSR-6 one, as the checkpoint's callback
     * accepts.
     */
    private static function call(callable $callback, CacheItemInterface $item, bool &$save): mixed
    {
        return $callback($item, $save);
    }
}
