<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

enum WorkerMode: string
{
    /** Consume until a stop request or a limit; wait with backoff while every queue is empty. */
    case CONTINUOUS = 'continuous';
    /** Process at most one job, then stop. */
    case ONCE = 'once';
    /** Process jobs until every queue is empty, without waiting, then stop. */
    case DRAIN = 'drain';
}
