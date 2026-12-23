<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

use DateTimeImmutable;

/** Immutable statistics snapshot. Durations are monotonic milliseconds; memory is in bytes. */
final class WorkerStats
{
    public function __construct(
        public readonly string $workerId,
        public readonly WorkerState $state,
        public readonly ?DateTimeImmutable $startedAt,
        public readonly int $uptimeMilliseconds,
        public readonly int $jobsProcessed,
        public readonly int $jobsCompleted,
        public readonly int $jobsRetried,
        public readonly int $jobsDeadLettered,
        public readonly int $leasesLost,
        public readonly int $uncertainOutcomes,
        public readonly int $unexpectedFailures,
        public readonly int $consecutiveFailures,
        public readonly int $connectionFailures,
        public readonly int $reconnects,
        public readonly int $observerFailures,
        public readonly int $busyMilliseconds,
        public readonly int $idleMilliseconds,
        public readonly int $lastJobMilliseconds,
        public readonly int $longestJobMilliseconds,
        public readonly int $memoryBytes,
        public readonly int $peakMemoryBytes,
        public readonly ?string $lastErrorType,
    ) {
    }

    /** Job failures of every kind: retries, dead letters, lost leases, uncertain outcomes and unexpected failures. */
    public function jobsFailed(): int
    {
        return $this->jobsRetried + $this->jobsDeadLettered + $this->leasesLost + $this->uncertainOutcomes
            + $this->unexpectedFailures;
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return [
            'worker_id' => $this->workerId,
            'state' => $this->state->value,
            'started_at' => $this->startedAt?->format('Y-m-d\TH:i:s.v\Z'),
            'uptime_ms' => $this->uptimeMilliseconds,
            'jobs_processed' => $this->jobsProcessed,
            'jobs_completed' => $this->jobsCompleted,
            'jobs_retried' => $this->jobsRetried,
            'jobs_dead_lettered' => $this->jobsDeadLettered,
            'leases_lost' => $this->leasesLost,
            'uncertain_outcomes' => $this->uncertainOutcomes,
            'unexpected_failures' => $this->unexpectedFailures,
            'consecutive_failures' => $this->consecutiveFailures,
            'connection_failures' => $this->connectionFailures,
            'reconnects' => $this->reconnects,
            'observer_failures' => $this->observerFailures,
            'busy_ms' => $this->busyMilliseconds,
            'idle_ms' => $this->idleMilliseconds,
            'last_job_ms' => $this->lastJobMilliseconds,
            'longest_job_ms' => $this->longestJobMilliseconds,
            'memory_bytes' => $this->memoryBytes,
            'peak_memory_bytes' => $this->peakMemoryBytes,
            'last_error_type' => $this->lastErrorType,
        ];
    }
}
