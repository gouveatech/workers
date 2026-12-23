<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Event;

enum WorkerEventType: string
{
    case STARTED = 'worker.started';
    case JOB_COMPLETED = 'worker.job_completed';
    case JOB_RETRY_SCHEDULED = 'worker.job_retry_scheduled';
    case JOB_DEAD_LETTERED = 'worker.job_dead_lettered';
    /** The lease expired or another worker recovered it before the acknowledgement, retry or dead-letter write. */
    case LEASE_LOST = 'worker.lease_lost';
    /** A driver failure hit an acknowledgement, retry or dead-letter write: the message may be delivered again. */
    case OUTCOME_UNCERTAIN = 'worker.outcome_uncertain';
    case UNEXPECTED_FAILURE = 'worker.unexpected_failure';
    case IDLE = 'worker.idle';
    case CONNECTION_FAILED = 'worker.connection_failed';
    case RECONNECTED = 'worker.reconnected';
    case STOPPING = 'worker.stopping';
    case STOPPED = 'worker.stopped';
}
