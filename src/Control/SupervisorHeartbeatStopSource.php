<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Control;

use GouveaTech\Queues\Clock\SystemClock;
use GouveaTech\Queues\Contract\ClockInterface;
use GouveaTech\Workers\Contract\MonotonicClockInterface;
use GouveaTech\Workers\Contract\StopSourceInterface;
use GouveaTech\Workers\Internal\Time;
use GouveaTech\Workers\Runtime\HrtimeClock;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\WorkerId;

/**
 * Stops a supervised worker whose supervisor stopped writing heartbeats, for example because it was killed:
 * the worker finishes its current job and exits instead of running unsupervised. The heartbeat time and this
 * check use the same host's wall clock; a large clock step can cause an early stop, never a missed one.
 */
final class SupervisorHeartbeatStopSource implements StopSourceInterface
{
    private ?int $lastCheck = null;

    public function __construct(
        private readonly ControlDirectory $directory,
        private readonly string $supervisorId,
        private readonly int $timeoutMilliseconds,
        private readonly ClockInterface $wallClock = new SystemClock(),
        private readonly MonotonicClockInterface $clock = new HrtimeClock(),
        private readonly ?string $runId = null,
    ) {
        WorkerId::assertValid($supervisorId);
        if ($timeoutMilliseconds < 1_000 || $timeoutMilliseconds > 3_600_000) {
            throw new \InvalidArgumentException('The supervisor heartbeat timeout must be between 1 second and 1 hour.');
        }
        if ($runId !== null && preg_match('/\A[a-f0-9]{32}\z/D', $runId) !== 1) {
            throw new \InvalidArgumentException('The supervisor run ID is invalid.');
        }
    }

    public function check(): ?StopReason
    {
        $now = $this->clock->milliseconds();
        if ($this->lastCheck !== null && $now - $this->lastCheck < min(1_000, intdiv($this->timeoutMilliseconds, 4))) {
            return null;
        }
        $this->lastCheck = $now;
        $heartbeat = $this->directory->heartbeatAt($this->supervisorId);
        if ($heartbeat === null || ($this->runId !== null && $this->directory->heartbeatRunId($this->supervisorId) !== $this->runId)
            || Time::milliseconds($this->wallClock->now()) - $heartbeat > $this->timeoutMilliseconds) {
            return StopReason::SUPERVISOR_LOST;
        }

        return null;
    }
}
