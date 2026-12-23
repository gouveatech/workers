<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

enum ProcessOutput: string
{
    /** Children write to the supervisor's own standard output and error. */
    case INHERIT = 'inherit';
    /** Children write to the null device. */
    case DISCARD = 'discard';
}
