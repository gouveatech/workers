<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

/** Monotonic milliseconds for durations and limits; never compared with wall-clock time or other processes. */
interface MonotonicClockInterface
{
    public function milliseconds(): int;
}
