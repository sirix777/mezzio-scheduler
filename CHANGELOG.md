# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to Semantic Versioning.

## [0.3.0] - 2026-12-23

### Added
- `schedule:list` shows the next run of interval tasks, counted from the stored scheduler state. Without a state the time is an estimate prefixed with `~`; when the storage cannot be opened, the command prints a warning and `-`.

### Changed
- A `state_dir` that can be written to but not entered is reported as not writable by all three commands.

## [0.2.0] - 2026-12-22

### Added
- `Storage\StorageInterface` makes the place of the checkpoint and the locks replaceable; the scheduler passes it the cache namespace with the prefix applied.
- `Storage\RedisStorage` keeps them in Redis, so that several hosts can run the scheduler with one active at a time.
- Config keys `scheduler.storage_client` and `scheduler.prefix`.

### Changed
- When a task lock cannot be taken because the storage fails, the command fails and the run stays due, instead of being logged and dropped.
- The checkpoint lock has a TTL of 300 seconds whatever the schedule.
- Task locks have a TTL of 300 seconds and are renewed while the task runs; the filesystem storage ignores it.
- A lock that cannot be released is logged as a warning instead of failing the command.
- `psr/cache` is a direct requirement.

## [0.1.0] - 2026-12-21

### Added
- `Scheduled` attribute and the `scheduler.tasks` config key declare which `laminas-cli` commands run on a cron expression or an interval; config is merged over the attribute and `false` disables a task.
- `schedule:run` starts due tasks and waits for them, `schedule:work` runs until `SIGTERM` or `SIGINT`, and `schedule:list` prints the tasks and their next cron run.
- Every task runs in its own process, never overlaps with itself, and runs once after downtime that missed several runs.
- On `SIGTERM` or `SIGINT`, `schedule:work` starts nothing new; due tasks that are left run after the restart.
- Invalid configuration fails all three commands before anything starts.
- A scheduled task cannot start the scheduler itself, also not through a container alias.
- Scheduler state under `scheduler.state_dir`, with a clear error when it cannot be saved.
- Logging through `Psr\Log\LoggerInterface` or the console; arguments are never logged.
- `ConfigProvider` with container factories.
- README with the cron line, the RoadRunner `service` block, configuration and limitations.
