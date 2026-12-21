<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler;

/**
 * @internal
 */
final readonly class Task
{
    /**
     * @param list<string>         $arguments
     * @param 'attribute'|'config' $source
     */
    public function __construct(
        public string $name,
        public ?string $cron,
        public ?int $every,
        public array $arguments,
        public string $source,
    ) {}
}
