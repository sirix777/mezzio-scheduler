<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

use DateInvalidTimeZoneException;
use DateTimeImmutable;
use DateTimeZone;
use Error;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use RuntimeException;
use Sirix\Mezzio\Scheduler\Attribute\Scheduled;
use Sirix\Mezzio\Scheduler\Command\RunCommand;
use Sirix\Mezzio\Scheduler\Command\WorkCommand;
use Sirix\Mezzio\Scheduler\Exception\SchedulerException;
use Symfony\Component\Scheduler\Trigger\CronExpressionTrigger;

use function array_diff_key;
use function array_filter;
use function array_flip;
use function array_is_list;
use function array_key_exists;
use function array_keys;
use function class_exists;
use function date_default_timezone_get;
use function implode;
use function in_array;
use function is_array;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;

/**
 * @internal
 */
final readonly class SchedulerConfig
{
    private const array SCHEDULER_KEYS = ['state_dir', 'timezone', 'tasks', 'prefix', 'storage_client'];
    private const array TASK_KEYS      = ['cron', 'every', 'arguments'];

    /**
     * @param array<string, mixed> $config the whole application config
     */
    public function __construct(private array $config) {}

    /**
     * @return list<Task>
     */
    public function tasks(): array
    {
        $entries = ($this->section() + [
            'tasks' => [],
        ])['tasks'];
        if (! is_array($entries)) {
            throw new SchedulerException('Config "scheduler.tasks" must be a map of command name to task options.');
        }

        $commands = $this->config['laminas-cli']['commands'] ?? [];
        $tasks    = [];

        foreach ($commands as $name => $serviceId) {
            $name       = (string) $name;
            $configured = array_key_exists($name, $entries);
            $entry      = $configured ? $entries[$name] : [];

            $attribute = is_string($serviceId) && class_exists($serviceId)
                ? (new ReflectionClass($serviceId))->getAttributes(Scheduled::class)[0] ?? null
                : null;

            if (false !== $entry && ($configured || null !== $attribute)) {
                if (in_array($serviceId, [RunCommand::class, WorkCommand::class], true)) {
                    // A nested worker waits for its parent's lock while the parent waits for it to exit.
                    throw new SchedulerException(sprintf('Scheduler task "%s": the scheduler cannot run itself.', $name));
                }

                try {
                    $scheduled = $attribute?->newInstance();
                } catch (Error $error) {
                    throw new SchedulerException(sprintf('Scheduler task "%s": invalid attribute: %s', $name, $error->getMessage()), 0, $error);
                }

                $tasks[] = $this->task($name, $scheduled, $entry);
            }
        }

        foreach (array_diff_key($entries, $commands) as $name => $_) {
            throw new SchedulerException(sprintf('Scheduler task "%s": no such command in "laminas-cli.commands".', $name));
        }

        return $tasks;
    }

    public function stateDir(): string
    {
        $dir = ($this->section() + [
            'state_dir' => 'data/scheduler',
        ])['state_dir'];
        if (! is_string($dir) || '' === $dir) {
            throw new SchedulerException('Config "scheduler.state_dir" must be a non-empty string.');
        }

        return $dir;
    }

    public function timezone(): DateTimeZone
    {
        $timezone = ($this->section() + [
            'timezone' => date_default_timezone_get(),
        ])['timezone'];
        if (! is_string($timezone)) {
            throw new SchedulerException('Config "scheduler.timezone" must be a time zone name.');
        }

        try {
            return new DateTimeZone($timezone);
        } catch (DateInvalidTimeZoneException $exception) {
            throw new SchedulerException(sprintf('Config "scheduler.timezone" is invalid: %s', $exception->getMessage()), 0, $exception);
        }
    }

    public function prefix(): string
    {
        $prefix = ($this->section() + [
            'prefix' => '',
        ])['prefix'];
        // No "_": the database caches of Symfony reject it in a namespace.
        if (! is_string($prefix) || 1 !== preg_match('/\A[A-Za-z0-9.-]*\z/', $prefix)) {
            throw new SchedulerException('Config "scheduler.prefix" must be a string of letters, digits, "." and "-".');
        }

        return $prefix;
    }

    public function storageClient(): ?string
    {
        $section = $this->section();
        if (! array_key_exists('storage_client', $section)) {
            return null;
        }

        if (! is_string($section['storage_client']) || '' === $section['storage_client']) {
            throw new SchedulerException('Config "scheduler.storage_client" must be a service name.');
        }

        return $section['storage_client'];
    }

    /**
     * The prefix cannot hold ":", so lock names of two applications never meet.
     *
     * @param non-empty-string $name
     *
     * @return non-empty-string the name of a lock of this application
     */
    public function prefixed(string $name): string
    {
        $prefix = $this->prefix();

        return '' === $prefix ? $name : $prefix . ':' . $name;
    }

    /**
     * @return non-empty-string
     */
    public function cacheNamespace(): string
    {
        $prefix = $this->prefix();

        // Cache namespaces do not allow ":".
        return '' === $prefix ? 'scheduler' : $prefix . '.scheduler';
    }

    /**
     * @return array<string, mixed>
     */
    private function section(): array
    {
        $section = ($this->config + [
            'scheduler' => [],
        ])['scheduler'];
        if (! is_array($section)) {
            throw new SchedulerException('Config "scheduler" must be an array.');
        }

        $unknown = array_diff_key($section, array_flip(self::SCHEDULER_KEYS));
        if ([] !== $unknown) {
            throw new SchedulerException(sprintf('Config "scheduler" has unknown keys: %s.', implode(', ', array_keys($unknown))));
        }

        return $section;
    }

    private function task(string $name, ?Scheduled $attribute, mixed $entry): Task
    {
        if (! is_array($entry)) {
            throw new SchedulerException(sprintf('Scheduler task "%s": options must be an array or false.', $name));
        }

        $unknown = array_diff_key($entry, array_flip(self::TASK_KEYS));
        if ([] !== $unknown) {
            throw new SchedulerException(sprintf('Scheduler task "%s": unknown keys: %s.', $name, implode(', ', array_keys($unknown))));
        }

        $cron      = $attribute?->cron;
        $every     = $attribute?->every;
        $arguments = $attribute->arguments ?? [];

        if (array_key_exists('cron', $entry) || array_key_exists('every', $entry)) {
            $cron  = $entry['cron'] ?? null;
            $every = $entry['every'] ?? null;
        }

        $arguments = ($entry + [
            'arguments' => $arguments,
        ])['arguments'];

        if (null !== $cron && null !== $every) {
            throw new SchedulerException(sprintf('Scheduler task "%s": set either "cron" or "every", not both.', $name));
        }

        if (null === $cron && null === $every) {
            throw new SchedulerException(sprintf('Scheduler task "%s": set "cron" or "every".', $name));
        }

        if (null !== $cron) {
            $this->assertCron($name, $cron);
        } elseif (! is_int($every) || $every < 1) {
            throw new SchedulerException(sprintf('Scheduler task "%s": "every" must be an integer of at least 1 second.', $name));
        }

        $isString = static fn (mixed $argument): bool => is_string($argument);
        if (! is_array($arguments) || ! array_is_list($arguments) || $arguments !== array_filter($arguments, $isString)) {
            throw new SchedulerException(sprintf('Scheduler task "%s": "arguments" must be a list of strings.', $name));
        }

        return new Task($name, $cron, $every, $arguments, $attribute instanceof Scheduled ? 'attribute' : 'config');
    }

    private function assertCron(string $name, mixed $cron): void
    {
        if (! is_string($cron)) {
            throw new SchedulerException(sprintf('Scheduler task "%s": "cron" must be a string.', $name));
        }

        try {
            // An impossible date such as 30 February only fails when the next run is computed.
            CronExpressionTrigger::fromSpec($cron)->getNextRunDate(new DateTimeImmutable());
        } catch (InvalidArgumentException|LogicException|RuntimeException $exception) {
            throw new SchedulerException(sprintf('Scheduler task "%s": invalid cron expression "%s".', $name, $cron), 0, $exception);
        }
    }
}
