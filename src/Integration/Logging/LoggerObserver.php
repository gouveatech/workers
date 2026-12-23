<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Logging;

use GouveaTech\Workers\Contract\SupervisorObserverInterface;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Event\SupervisorEvent;
use GouveaTech\Workers\Event\SupervisorEventType;
use GouveaTech\Workers\Event\WorkerEvent;
use GouveaTech\Workers\Event\WorkerEventType;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;

/**
 * Logs worker and supervisor events through any PSR-3 logger, such as gouveatech/logging. The context holds
 * identifiers, counters and exception class names only, never payloads, lease tokens or DSNs.
 */
final class LoggerObserver implements WorkerObserverInterface, SupervisorObserverInterface
{
    public function __construct(private readonly LoggerInterface $logger, private readonly bool $logIdle = false)
    {
    }

    public function onWorkerEvent(WorkerEvent $event): void
    {
        if ($event->type === WorkerEventType::IDLE && !$this->logIdle) {
            return;
        }
        $level = match ($event->type) {
            WorkerEventType::JOB_COMPLETED, WorkerEventType::IDLE => LogLevel::DEBUG,
            WorkerEventType::STARTED, WorkerEventType::STOPPING, WorkerEventType::STOPPED => LogLevel::INFO,
            WorkerEventType::JOB_RETRY_SCHEDULED, WorkerEventType::RECONNECTED => LogLevel::NOTICE,
            WorkerEventType::LEASE_LOST, WorkerEventType::OUTCOME_UNCERTAIN, WorkerEventType::CONNECTION_FAILED => LogLevel::WARNING,
            WorkerEventType::JOB_DEAD_LETTERED, WorkerEventType::UNEXPECTED_FAILURE => LogLevel::ERROR,
        };
        $this->logger->log($level, 'Worker {worker_id}: {event}', $event->context() + $this->counters($event));
    }

    public function onSupervisorEvent(SupervisorEvent $event): void
    {
        $level = match ($event->type) {
            SupervisorEventType::STARTED, SupervisorEventType::PROCESS_STARTED, SupervisorEventType::STOPPING,
            SupervisorEventType::STOPPED => LogLevel::INFO,
            SupervisorEventType::RESTART_SCHEDULED => LogLevel::NOTICE,
            SupervisorEventType::PROCESS_EXITED => $event->exitCode === 0 || $event->exitCode === 75 ? LogLevel::INFO : LogLevel::WARNING,
            SupervisorEventType::PROCESS_KILLED, SupervisorEventType::PROCESS_LAUNCH_FAILED => LogLevel::WARNING,
            SupervisorEventType::RESTART_LIMIT_REACHED => LogLevel::ERROR,
        };
        $this->logger->log($level, 'Supervisor {supervisor_id}: {event}', $event->context());
    }

    /** @return array<string, int> */
    private function counters(WorkerEvent $event): array
    {
        if (!in_array($event->type, [WorkerEventType::STOPPED, WorkerEventType::STOPPING], true)) {
            return [];
        }
        $stats = $event->stats;

        return [
            'jobs_processed' => $stats->jobsProcessed,
            'jobs_completed' => $stats->jobsCompleted,
            'jobs_failed' => $stats->jobsFailed(),
            'reconnects' => $stats->reconnects,
            'uptime_ms' => $stats->uptimeMilliseconds,
            'peak_memory_bytes' => $stats->peakMemoryBytes,
        ];
    }
}
