# sirix/mezzio-scheduler

Runs `laminas-cli` console commands on a schedule. One entry point, either system cron or a long-running worker such as a RoadRunner service, starts every task when it is due. The schedule is declared by an attribute on the command or in config.

## Installation

```bash
composer require sirix/mezzio-scheduler
```

Requires PHP 8.3-8.6 and `laminas/laminas-cli`. With `laminas/laminas-component-installer` the `ConfigProvider` is registered for you; otherwise add `Sirix\Mezzio\Scheduler\ConfigProvider` to your config aggregator.

`ext-pcntl` is needed by `schedule:work` only.

The public API is the `Scheduled` attribute, `ConfigProvider`, `SchedulerException`, `Storage\StorageInterface`, the service names `Storage\FilesystemStorage` and `Storage\RedisStorage`, the config keys and the command names; everything else is `@internal` and may change in any release.

## Commands

- `schedule:run` starts every task that is due, waits for them to finish and exits. Exit code 1 if a task failed. Call it from system cron.
- `schedule:work` runs until stopped, starts due tasks once a second and does not wait for them. Exit code 0 after `SIGTERM` or `SIGINT`, even if tasks failed: failures are in the log.
- `schedule:list` prints the tasks, their schedule, arguments, the next run and where the schedule comes from (`attribute` or `config`). It starts nothing and does not change the state. For interval tasks it reads the state; before the first scheduler call, or when the state is lost or cannot be read, their time is prefixed with `~`: it is the run if the scheduler started right now. If the storage cannot be opened, they get `-` and a warning; this includes a `state_dir` that the current user cannot write to or create. With `schedule:run` from cron a task starts at the first call at or after the shown time.

Every task runs in its own process, so a slow or failed task does not affect the others. A task never overlaps with itself: while it runs, a due run is skipped with a warning. After downtime a task that missed several runs runs once.

## Declaring tasks

A task is an existing `laminas-cli` command registered in `laminas-cli.commands`. Add the attribute to the command class:

```php
use Sirix\Mezzio\Scheduler\Attribute\Scheduled;
use Symfony\Component\Console\Command\Command;

#[Scheduled(cron: '0 3 * * *')]
final class EventsPruneCommand extends Command
{
}

#[Scheduled(every: 3600, arguments: ['--days', '30'])]
final class CleanupCommand extends Command
{
}
```

Set exactly one of `cron` (an expression, `@daily` and the like are allowed, hashed ones such as `#daily` are not) and `every` (seconds, at least 1). `arguments` are passed to the command as separate values, never through a shell. The attribute is not inherited from a parent class. Commands are not instantiated to read it.

## Configuration

```php
return [
    'scheduler' => [
        'state_dir' => 'data/scheduler',   // default, used by the filesystem storage
        'prefix'    => '',                 // default, see "Storage"
        'timezone'  => 'UTC',              // default: PHP's default time zone
        'tasks'     => [
            'events:prune' => ['cron' => '30 4 * * *'],
            'cleanup'      => ['every' => 600, 'arguments' => ['--days', '7']],
            'legacy:sync'  => false,
        ],
    ],
];
```

A `tasks` entry is keyed by command name and merged over the attribute field by field: `cron` or `every` replaces the attribute's schedule, whatever kind it was, and `arguments` replaces the whole list. An entry for a command without the attribute schedules it, which is how third-party commands are scheduled. `false` disables the task.

`ConfigAggregator` appends list values from different files. Set `arguments` of one command in one config file only, or the lists are joined.

Invalid configuration, such as an unknown command, both or neither of `cron` and `every`, a bad expression or time zone, an unknown key, a wrong type or `null`, or scheduling `schedule:run` or `schedule:work` itself, makes the three commands fail with a message naming the task, before anything is started. `vendor/bin/laminas list` keeps working.

Every task gets the environment variable `SIRIX_SCHEDULER_TASK` with its own name, and `schedule:run` and `schedule:work` fail when it is set. This also stops a task that reaches the scheduler through a container alias or another command, which `schedule:list` does not detect. The variable is inherited by everything a task starts, including processes that outlive it: a daemon started by a task cannot run the scheduler unless the variable is removed from its environment.

The configuration is read once at start. Restart the worker after a deploy.

## System cron

```cron
* * * * * cd /app && php vendor/bin/laminas schedule:run
```

With one call per minute, an interval below 60 seconds gives one run per call. `schedule:run` releases its checkpoint lock before it waits for its tasks, so a slow task does not block the next call.

## RoadRunner

```yaml
service:
  scheduler:
    command: "php vendor/bin/laminas schedule:work"
    process_num: 1
    remain_after_exit: true
    restart_sec: 2
    timeout_stop_sec: 90
```

RoadRunner resolves the relative `vendor/bin/laminas` from its own working directory: start `rr` in the project directory or with `-w /app`.

On `SIGTERM` or `SIGINT` the worker starts nothing new, waits for the running tasks and exits. It sets no wait limit: `timeout_stop_sec` is the limit. Without `ext-pcntl` the command refuses to start.

The worker waits for running tasks only when it alone is signalled. Ctrl-C in a terminal, or a supervisor that signals the whole process group, stops the tasks too. systemd does this by default (`KillMode=control-group`); use `KillMode=mixed`.

The worker holds the checkpoint lock while it lives. A second `schedule:work` stays idle until the first exits, and `schedule:run` starts nothing meanwhile.

## Storage

The checkpoint and the locks are kept in the state directory by default. To keep them elsewhere, point the `StorageInterface` alias at another service.

### Redis

```php
use Sirix\Mezzio\Scheduler\Storage\RedisStorage;
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;

return [
    'dependencies' => [
        'aliases' => [
            StorageInterface::class => RedisStorage::class,
        ],
    ],
    'scheduler' => [
        'storage_client' => 'app.redis', // container service: ext-redis, Redis cluster or Predis client
        'prefix'         => 'shop',      // letters, digits, "." and "-"
    ],
];
```

Both keys are required. Install `ext-redis` or `predis/predis`; the client is yours to configure and register. `prefix` keeps applications that share a server apart: it is added to every lock name and to the cache namespace.

Several hosts can run the scheduler on one Redis: one is active and the others stand by. Task locks prevent the same task from running twice at a time across them.

- Hosts need synchronised clocks and the same task configuration.
- A standby takes over only after the checkpoint lock expires, about 5 minutes after the active scheduler dies. A clean stop releases it once the running tasks have finished.
- One failed Redis command can end `schedule:work`: it starts nothing new, waits for its running tasks and exits with an error. Run it under a supervisor that restarts it. A run whose task could not be locked stays due.
- A task lock lives 300 seconds and is renewed while the scheduler waits for the task. After `SIGKILL` of the scheduler, an outage longer than that or lost keys, a running task can overlap with a run started by another scheduler.
- Prefer Predis if tasks can run longer than a few minutes. An `ext-redis` client does not reconnect after the server went away, for example on a restart, so the locks of the tasks running then are not renewed and expire.
- Redis must not evict or lose the keys, or missed runs are not caught up and tasks can overlap: use `noeviction` with persistence.
- A failed read of the state looks like no state. If the following write succeeds, missed runs are skipped.

### Own storage

Implement `StorageInterface`: `lockStore()` returns a `symfony/lock` store that either holds a lock until it is released or supports expiration, `cache()` returns a PSR-6 pool for the given namespace that also implements the Symfony `CacheInterface`, as every `symfony/cache` adapter does. Implement `Stringable` as well to name the place in error messages. `prefix` is already part of the lock names and of the namespace, so pass the namespace on unchanged. Give the pool no default lifetime: an expired checkpoint is lost state, and any read, also by `schedule:list`, may delete it.

For example, a database through PDO:

```php
use Sirix\Mezzio\Scheduler\Storage\StorageInterface;
use Symfony\Component\Cache\Adapter\PdoAdapter;
use Symfony\Component\Lock\Store\PdoStore;

final readonly class PdoStorage implements StorageInterface
{
    public function __construct(private \PDO $pdo) {}

    public function lockStore(): PdoStore
    {
        return new PdoStore($this->pdo);
    }

    public function cache(string $namespace): PdoAdapter
    {
        return new PdoAdapter($this->pdo, $namespace);
    }
}
```

Register it in the container with a factory that passes the connection, and point the `StorageInterface` alias at it; `storage_client` is only read by `RedisStorage`. Both classes create their table on first use, but several processes starting at the same time on an empty database can fail once; create the tables in a migration when several hosts run the scheduler or the database user may not create them.

PDO does not reconnect: after a lost connection `schedule:work` waits for its running tasks and exits with an error, so run it under a supervisor that restarts it. Its locks stay in the table until they expire, so the restarted worker can stand by for about 5 minutes, and a task that runs longer than that after the loss can overlap with a new run. As with Redis, hosts need synchronised clocks and the same task configuration.

Avoid `MysqlStore` and `PostgreSqlStore` for the locks: the server drops them together with the connection, while the tasks still run.

With `sirix/cycle-orm-factory` the factory can reuse the connection settings of Cycle:

```php
use Psr\Container\ContainerInterface;

final class PdoStorageFactory
{
    public function __invoke(ContainerInterface $container): PdoStorage
    {
        // "mysql" is the name of the connection in "cycle.db-config".
        $connection = $container->get('config')['cycle']['db-config']['connections']['mysql']->connection;

        return new PdoStorage(new \PDO(
            $connection->getDsn(),
            $connection->getUsername(),
            $connection->getPassword(),
            $connection->getOptions(),
        ));
    }
}
```

The storage opens its own connection, because Cycle does not expose its PDO object. The tables are named `lock_keys` and `cache_items`, without the table prefix of Cycle and, on PostgreSQL, outside the `schema` set in its connection.

Switching storage or changing `prefix` does not move the locks and the state: stop every scheduler and wait for every task first.

## State directory

This section describes the filesystem storage.


`state_dir` keeps the checkpoint and the lock files. It is created when missing and must be writable by the user that runs the scheduler, including files made earlier by another user such as root. If the state cannot be saved, `schedule:run` and `schedule:work` fail with an error before anything starts.

A relative `state_dir` resolves from the project root, so a deploy into release directories needs an absolute path shared by all releases.

Keep `state_dir` on a persistent volume. When it is lost, for example with a recreated container, missed runs are not caught up and intervals start over.

If the scheduler ran while the system clock was wrongly ahead, nothing is due until that time comes; reset `state_dir` to recover.

Before deleting or replacing `state_dir`, stop every scheduler, including the cron line, and wait until all tasks have exited, also those left by a killed scheduler. A running process keeps its locks on the old files, so a scheduler using the new directory could start the same task a second time.

## Logging

Messages go to the `Psr\Log\LoggerInterface` from the container when one is registered, otherwise to the console. Started and finished tasks are logged at info level, failed tasks at error, skipped ones at warning. Arguments are never logged. The console shows errors and warnings always, and started and finished messages with `-vv`. `-v` or `-q` given to the scheduler also applies to the tasks, through `SHELL_VERBOSITY`. A task's own output is passed through as it arrives.

## Limitations

- The first call only records the starting point and runs nothing.
- An interval is counted from the moment the state was created, not from the end of the previous run; the first run comes after one full interval. Prefer `cron` for anything rarer than hourly, because a restart that loses the state restarts every interval.
- The checkpoint is shared by all tasks and moves only when something runs. A task that is newly added may run once right away, if its time fell after the last recorded run.
- After downtime the missed times are stepped through before anything starts, which takes a few seconds for `every: 1` after a month and proportionally less for longer intervals.
- When `schedule:work` is stopped between two starts, the remaining due tasks run after the restart. If that restart also changes the task list, one of them may be missed or run twice.
- With the filesystem storage: one host and one state directory, without coordination between servers.
- No timeouts, retries, jitter, per-task time zones, run history or hooks. A failed task waits for its next due time.
- A `--container` option or `php -d` flags given to the scheduler are not passed on to the tasks.
- With the filesystem storage, if the scheduler is killed with `SIGKILL`, or `schedule:run` is stopped by any signal, surviving tasks inherit the lock files. No task overlaps itself, but until all of them have exited some or all due tasks are not started, and the scheduler logs a warning meanwhile.

## License

MIT
