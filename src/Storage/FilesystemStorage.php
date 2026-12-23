<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Storage;

use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Stringable;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Lock\Store\FlockStore;

use function dirname;
use function file_exists;
use function is_dir;
use function is_writable;
use function mkdir;
use function sprintf;

/**
 * @internal the class name is public as a service id only
 */
final readonly class FilesystemStorage implements StorageInterface, Stringable
{
    public function __construct(private SchedulerConfig $config) {}

    public function __toString(): string
    {
        return $this->config->stateDir();
    }

    public function lockStore(): FlockStore
    {
        return new FlockStore($this->directory());
    }

    public function cache(string $namespace): FilesystemAdapter
    {
        return new FilesystemAdapter($namespace, 0, $this->directory());
    }

    /**
     * Creating the cache creates its directory, which a reader must not do.
     */
    public function hasNamespace(string $namespace): bool
    {
        $stateDir = $this->config->stateDir();

        // An existing directory is checked, so that a closed one is not taken for a missing one.
        if (file_exists($stateDir)) {
            return is_dir($this->directory() . '/' . $namespace);
        }

        $parent = dirname($stateDir);
        while (! file_exists($parent) && dirname($parent) !== $parent) {
            $parent = dirname($parent);
        }

        // The scheduler would fail to create the directory here.
        if (! $this->isUsable($parent)) {
            throw $this->cannotBeCreated($stateDir);
        }

        return false;
    }

    private function directory(): string
    {
        $stateDir = $this->config->stateDir();

        // mkdir() warns on failure and loses a race with another process; the checks below are the real signal.
        if (! is_dir($stateDir) && ! @mkdir($stateDir, 0o777, true) && ! is_dir($stateDir)) {
            throw $this->cannotBeCreated($stateDir);
        }

        if (! $this->isUsable($stateDir)) {
            throw new SchedulerException(sprintf('Scheduler state directory "%s" is not writable.', $stateDir));
        }

        return $stateDir;
    }

    private function isUsable(string $directory): bool
    {
        // The dot is found only with the permission to enter; is_executable() does not tell that on Windows.
        return is_dir($directory . '/.') && is_writable($directory);
    }

    private function cannotBeCreated(string $stateDir): SchedulerException
    {
        return new SchedulerException(sprintf('Scheduler state directory "%s" cannot be created.', $stateDir));
    }
}
