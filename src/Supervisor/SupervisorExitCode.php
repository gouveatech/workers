<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

enum SupervisorExitCode: int
{
    /** Every worker stopped within the graceful timeout. */
    case STOPPED = 0;
    /** Stopped on request, but at least one worker had to be terminated after the graceful timeout. */
    case FORCED = 1;
    case USAGE = 64;
    /** Workers crashed more often than the restart limit allows, or the supervisor failed internally. */
    case SOFTWARE = 70;
}
