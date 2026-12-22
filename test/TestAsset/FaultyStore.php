<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\TestAsset;

use Closure;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\FlockStore;
use Throwable;

/**
 * A flock store whose refresh and release can be made to fail.
 */
final class FaultyStore implements PersistingStoreInterface
{
    /** @var list<float> */
    public array $refreshes = [];

    /** @var null|Closure(int): ?Throwable gets the number of the refresh; the first one belongs to acquiring */
    public ?Closure $refreshFailure = null;

    public ?Throwable $releaseFailure = null;

    private readonly FlockStore $store;

    public function __construct(string $directory)
    {
        $this->store = new FlockStore($directory);
    }

    public function save(Key $key): void
    {
        $this->store->save($key);
    }

    public function putOffExpiration(Key $key, float $ttl): void
    {
        $this->refreshes[] = $ttl;
        $failure           = $this->refreshFailure instanceof Closure ? ($this->refreshFailure)(\count($this->refreshes)) : null;
        if ($failure instanceof Throwable) {
            throw $failure;
        }
    }

    public function delete(Key $key): void
    {
        $this->failRelease();
        $this->store->delete($key);
    }

    public function exists(Key $key): bool
    {
        $this->failRelease();

        return $this->store->exists($key);
    }

    private function failRelease(): void
    {
        if ($this->releaseFailure instanceof Throwable) {
            throw $this->releaseFailure;
        }
    }
}
