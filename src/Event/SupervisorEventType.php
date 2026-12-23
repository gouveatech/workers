<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Event;

enum SupervisorEventType: string
{
    case STARTED = 'supervisor.started';
    case PROCESS_STARTED = 'supervisor.process_started';
    case PROCESS_LAUNCH_FAILED = 'supervisor.process_launch_failed';
    case PROCESS_EXITED = 'supervisor.process_exited';
    case RESTART_SCHEDULED = 'supervisor.restart_scheduled';
    case RESTART_LIMIT_REACHED = 'supervisor.restart_limit_reached';
    case STOPPING = 'supervisor.stopping';
    case PROCESS_KILLED = 'supervisor.process_killed';
    case STOPPED = 'supervisor.stopped';
}
