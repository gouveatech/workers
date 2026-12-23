<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Workers\Contract\ResourceMonitorInterface;

final class FakeResources implements ResourceMonitorInterface
{
    public int $memory = 16_777_216;
    public int $collections = 0;

    public function memoryUsage(): int
    {
        return $this->memory;
    }

    public function peakMemoryUsage(): int
    {
        return $this->memory;
    }

    public function collectGarbage(): void
    {
        $this->collections++;
    }
}
