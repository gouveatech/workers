<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

enum StopReason: string
{
    case STOP_REQUESTED = 'stop_requested';
    case SUPERVISOR_LOST = 'supervisor_lost';
    case JOB_PROCESSED = 'job_processed';
    case QUEUES_EMPTY = 'queues_empty';
    case MAX_IDLE = 'max_idle';
    case MAX_JOBS = 'max_jobs';
    case MAX_RUNTIME = 'max_runtime';
    case MAX_MEMORY = 'max_memory';
    case MAX_CONSECUTIVE_FAILURES = 'max_consecutive_failures';
    case CONNECTION_UNAVAILABLE = 'connection_unavailable';
    case ISOLATION_BREACH = 'isolation_breach';
    case UNEXPECTED_FAILURE = 'unexpected_failure';

    public function exitCode(): WorkerExitCode
    {
        return match ($this) {
            self::STOP_REQUESTED, self::SUPERVISOR_LOST, self::JOB_PROCESSED, self::QUEUES_EMPTY, self::MAX_IDLE => WorkerExitCode::STOPPED,
            self::MAX_JOBS, self::MAX_RUNTIME, self::MAX_MEMORY => WorkerExitCode::RECYCLE,
            self::MAX_CONSECUTIVE_FAILURES => WorkerExitCode::FAILURE_LIMIT,
            self::CONNECTION_UNAVAILABLE => WorkerExitCode::UNAVAILABLE,
            self::ISOLATION_BREACH, self::UNEXPECTED_FAILURE => WorkerExitCode::SOFTWARE,
        };
    }
}
