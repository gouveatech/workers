<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Workers\StopReason;

/** A polled origin of stop requests, such as a control directory or a supervisor heartbeat. */
interface StopSourceInterface
{
    /** Return a reason once a stop is requested; implementations throttle their own I/O. */
    public function check(): ?StopReason;
}
