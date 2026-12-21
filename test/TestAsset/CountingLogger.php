<?php

declare(strict_types=1);

namespace SirixTest\Mezzio\Scheduler\TestAsset;

use Psr\Log\AbstractLogger;
use Stringable;

use function str_contains;

final class CountingLogger extends AbstractLogger
{
    /** @var list<string> */
    private array $messages = [];

    /** @param array<string, mixed> $context */
    public function log(mixed $level, string|Stringable $message, array $context = []): void
    {
        $this->messages[] = (string) $message;
    }

    public function count(string $message): int
    {
        $count = 0;
        foreach ($this->messages as $logged) {
            if (str_contains($logged, $message)) {
                ++$count;
            }
        }

        return $count;
    }
}
