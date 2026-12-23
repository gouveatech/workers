<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

/**
 * Process exit codes of a worker command. 64, 69, 70 and 75 follow the BSD sysexits meanings; 76 and 130 are
 * documented GouveaTech values. A supervisor restarts every worker that exits while it runs, and counts every
 * code other than STOPPED and RECYCLE as a crash for its backoff and restart limit.
 */
enum WorkerExitCode: int
{
    /** Stopped on request, finished a single job, drained its queues, or stayed idle up to its limit. */
    case STOPPED = 0;
    /** Invalid command-line arguments or configuration. */
    case USAGE = 64;
    /** The queue connection stayed unavailable after every reconnection attempt. */
    case UNAVAILABLE = 69;
    /** An isolation breach or an unexpected internal failure. */
    case SOFTWARE = 70;
    /** A resource limit was reached (jobs, lifetime, memory): restart the process to recycle it. */
    case RECYCLE = 75;
    /** Too many consecutive job failures. */
    case FAILURE_LIMIT = 76;
    /** A second stop signal ended the process without waiting for the current job. */
    case FORCED = 130;
}
