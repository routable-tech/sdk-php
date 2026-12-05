<?php

declare(strict_types=1);

namespace Routable\Tests\Support;

use Routable\Log\LogEvent;
use Routable\Log\Logger;

/**
 * A {@see Logger} that keeps every event, in order.
 */
final class RecordingLogger implements Logger
{
    /** @var list<LogEvent> */
    public array $events = [];

    public function log(LogEvent $event): void
    {
        $this->events[] = $event;
    }

    public function last(): LogEvent
    {
        $last = end($this->events);
        if ($last === false) {
            throw new \LogicException('Nothing was logged.');
        }

        return $last;
    }

    /**
     * Everything that was logged, as one string, for leak sweeps.
     */
    public function text(): string
    {
        return json_encode(array_map(static fn(LogEvent $e): array => $e->toArray(), $this->events), \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * `type:attempt` of every event, in order.
     *
     * @return list<string>
     */
    public function sequence(): array
    {
        return array_map(static fn(LogEvent $e): string => $e->type->value . ':' . $e->attempt, $this->events);
    }
}
