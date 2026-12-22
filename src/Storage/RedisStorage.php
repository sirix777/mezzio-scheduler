<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Storage;

use Closure;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Symfony\Component\Cache\Adapter\RedisAdapter;
use Symfony\Component\Lock\Store\RedisStore;
use Throwable;
use TypeError;

use function get_debug_type;
use function sprintf;

/**
 * @internal the class name is public as a service id only
 */
final class RedisStorage implements StorageInterface
{
    private mixed $resolved = null;

    /**
     * @param Closure(string): mixed $client resolves a service id; called only when the storage is used
     */
    public function __construct(private readonly SchedulerConfig $config, private readonly Closure $client) {}

    public function lockStore(): RedisStore
    {
        [$id, $client] = $this->client();

        try {
            return new RedisStore($client);
        } catch (TypeError $error) {
            throw $this->notAClient($id, $client, $error);
        }
    }

    public function cache(): RedisAdapter
    {
        [$id, $client] = $this->client();

        try {
            return new RedisAdapter($client, $this->config->cacheNamespace());
        } catch (TypeError $error) {
            throw $this->notAClient($id, $client, $error);
        }
    }

    /**
     * @return array{string, mixed}
     */
    private function client(): array
    {
        $id = $this->config->redisClient()
            ?? throw new SchedulerException('Config "scheduler.redis_client" is required by the Redis storage.');

        // Without a prefix two applications on one server would share their locks and state.
        if ('' === $this->config->prefix()) {
            throw new SchedulerException('Config "scheduler.prefix" is required by the Redis storage.');
        }

        try {
            // Once: a service that is not shared would put the locks and the state on two connections.
            return [$id, $this->resolved ??= ($this->client)($id)];
        } catch (Throwable $exception) {
            throw new SchedulerException(sprintf('Redis client "%s" cannot be created: %s', $id, $exception->getMessage()), 0, $exception);
        }
    }

    private function notAClient(string $id, mixed $client, TypeError $error): SchedulerException
    {
        return new SchedulerException(sprintf('Service "%s" is not a Redis client, got %s.', $id, get_debug_type($client)), 0, $error);
    }
}
