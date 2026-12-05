<?php

declare(strict_types=1);

namespace Routable\Tests\Support;

use Routable\Internal\Sleeper;

/**
 * A {@see Sleeper} that records waits instead of sleeping.
 */
final class FakeSleeper implements Sleeper
{
    /** @var list<float> Every wait asked for, in seconds, in order. */
    public array $sleeps = [];

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
    }
}
