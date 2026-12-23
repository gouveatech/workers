<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

final class WorkerResult
{
    public function __construct(
        public readonly WorkerMode $mode,
        public readonly StopReason $reason,
        public readonly WorkerStats $stats,
    ) {
    }

    public function exitCode(): WorkerExitCode
    {
        return $this->reason->exitCode();
    }
}
