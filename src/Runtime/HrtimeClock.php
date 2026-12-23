<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Runtime;

use GouveaTech\Workers\Contract\MonotonicClockInterface;

final class HrtimeClock implements MonotonicClockInterface
{
    public function milliseconds(): int
    {
        return intdiv(hrtime(true), 1_000_000);
    }
}
