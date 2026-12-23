<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

interface ResourceMonitorInterface
{
    /** Bytes currently allocated from the system by this process. */
    public function memoryUsage(): int;

    public function peakMemoryUsage(): int;

    /** Free memory that is no longer reachable between jobs. */
    public function collectGarbage(): void;
}
