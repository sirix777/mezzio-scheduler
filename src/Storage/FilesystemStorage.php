<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Storage;

use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Sirix\Mezzio\Scheduler\SchedulerConfig;
use Stringable;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Lock\Store\FlockStore;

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

    public function cache(): FilesystemAdapter
    {
        return new FilesystemAdapter($this->config->prefixed('scheduler'), 0, $this->directory());
    }

    private function directory(): string
    {
        $stateDir = $this->config->stateDir();

        // mkdir() warns on failure and loses a race with another process; the checks below are the real signal.
        if (! is_dir($stateDir) && ! @mkdir($stateDir, 0o777, true) && ! is_dir($stateDir)) {
            throw new SchedulerException(sprintf('Scheduler state directory "%s" cannot be created.', $stateDir));
        }

        if (! is_writable($stateDir)) {
            throw new SchedulerException(sprintf('Scheduler state directory "%s" is not writable.', $stateDir));
        }

        return $stateDir;
    }
}
