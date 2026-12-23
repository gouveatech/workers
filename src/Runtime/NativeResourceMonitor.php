<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Runtime;

use GouveaTech\Workers\Contract\ResourceMonitorInterface;

final class NativeResourceMonitor implements ResourceMonitorInterface
{
    public function memoryUsage(): int
    {
        return memory_get_usage(true);
    }

    public function peakMemoryUsage(): int
    {
        return memory_get_peak_usage(true);
    }

    public function collectGarbage(): void
    {
        gc_collect_cycles();
    }
}
