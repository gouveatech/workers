<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Workers\Exception\IsolationBreachException;

/**
 * Proves that no job state survived into the worker between jobs. The worker checks every guard before it
 * reserves a job and after each job; a breach stops the worker before another job can observe the leak.
 */
interface IsolationGuardInterface
{
    /** @throws IsolationBreachException */
    public function assertClean(): void;
}
