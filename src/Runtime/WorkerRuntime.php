<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Runtime;

use GouveaTech\Queues\Clock\SystemClock;
use GouveaTech\Queues\Contract\ClockInterface;
use GouveaTech\Queues\Contract\JitterSourceInterface;
use GouveaTech\Queues\Retry\RandomJitterSource;
use GouveaTech\Workers\Contract\MonotonicClockInterface;
use GouveaTech\Workers\Contract\ResourceMonitorInterface;
use GouveaTech\Workers\Contract\SleeperInterface;

/** Time, waiting, memory and randomness of a worker or supervisor, each replaceable for deterministic tests. */
final class WorkerRuntime
{
    public readonly ClockInterface $clock;
    public readonly MonotonicClockInterface $monotonic;
    public readonly SleeperInterface $sleeper;
    public readonly ResourceMonitorInterface $resources;
    public readonly JitterSourceInterface $jitter;

    public function __construct(
        ?ClockInterface $clock = null,
        ?MonotonicClockInterface $monotonic = null,
        ?SleeperInterface $sleeper = null,
        ?ResourceMonitorInterface $resources = null,
        ?JitterSourceInterface $jitter = null,
    ) {
        $this->clock = $clock ?? new SystemClock();
        $this->monotonic = $monotonic ?? new HrtimeClock();
        $this->sleeper = $sleeper ?? new SystemSleeper();
        $this->resources = $resources ?? new NativeResourceMonitor();
        $this->jitter = $jitter ?? new RandomJitterSource();
    }
}
