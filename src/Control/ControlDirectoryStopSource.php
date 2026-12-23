<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Control;

use GouveaTech\Workers\Contract\MonotonicClockInterface;
use GouveaTech\Workers\Contract\StopSourceInterface;
use GouveaTech\Workers\Runtime\HrtimeClock;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\WorkerId;

/**
 * Polls the control directory for a stop request addressed to this worker or to every worker. Requests older
 * than $notBeforeMs (Unix milliseconds) are stale and ignored, so a request left by an earlier process with
 * the same ID cannot stop a new one. A supervisor passes the launch time, which precedes any request it makes.
 */
final class ControlDirectoryStopSource implements StopSourceInterface
{
    private ?int $lastCheck = null;

    public function __construct(
        private readonly ControlDirectory $directory,
        private readonly string $workerId,
        private readonly int $notBeforeMs,
        private readonly int $intervalMilliseconds = 500,
        private readonly MonotonicClockInterface $clock = new HrtimeClock(),
    ) {
        WorkerId::assertValid($workerId);
        if ($notBeforeMs < 0 || $intervalMilliseconds < 0 || $intervalMilliseconds > 60_000) {
            throw new \InvalidArgumentException('Control directory polling settings are invalid.');
        }
    }

    public function check(): ?StopReason
    {
        $now = $this->clock->milliseconds();
        if ($this->lastCheck !== null && $now - $this->lastCheck < $this->intervalMilliseconds) {
            return null;
        }
        $this->lastCheck = $now;
        foreach ([$this->workerId, null] as $target) {
            $requestedAt = $this->directory->stopRequestedAt($target);
            if ($requestedAt !== null && $requestedAt >= $this->notBeforeMs) {
                return StopReason::STOP_REQUESTED;
            }
        }

        return null;
    }
}
