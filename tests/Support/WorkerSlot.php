<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Workers\Worker;

/** Holds a worker that a handler built earlier needs to reach once the worker exists. */
final class WorkerSlot
{
    public ?Worker $worker = null;
}
