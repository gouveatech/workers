<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

enum WorkerState: string
{
    case CREATED = 'created';
    case STARTING = 'starting';
    case IDLE = 'idle';
    case PROCESSING = 'processing';
    case RECONNECTING = 'reconnecting';
    case STOPPING = 'stopping';
    case STOPPED = 'stopped';
}
