<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

use GouveaTech\Workers\Contract\ProcessHandleInterface;

/** @internal One position of the supervised pool and the process currently filling it. */
final class SupervisedSlot
{
    public ?ProcessHandleInterface $handle = null;
    public ?string $workerId = null;
    public int $crashes = 0;

    public function __construct(public readonly int $number, public int $restartAt)
    {
    }

    public function vacate(int $restartAt, int $crashes): void
    {
        $this->handle = null;
        $this->workerId = null;
        $this->restartAt = $restartAt;
        $this->crashes = $crashes;
    }
}
