# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to Semantic Versioning.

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
