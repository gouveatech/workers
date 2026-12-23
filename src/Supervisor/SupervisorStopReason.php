<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

enum SupervisorStopReason: string
{
    case STOP_REQUESTED = 'stop_requested';
    case RESTART_LIMIT = 'restart_limit';
    case UNEXPECTED_FAILURE = 'unexpected_failure';
}
