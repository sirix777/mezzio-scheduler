<?php

declare(strict_types=1);

namespace Sirix\Mezzio\Scheduler\Attribute;

use Attribute;

#[Attribute(Attribute::TARGET_CLASS)]
final readonly class Scheduled
{
    /**
     * @param list<string> $arguments
     */
    public function __construct(public ?string $cron = null, public ?int $every = null, public array $arguments = []) {}
}
