<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Workers\Event\WorkerEvent;

/**
 * Receives worker lifecycle events. Events never carry payloads, lease tokens, DSNs or exception messages.
 * An observer that throws is counted in the statistics and does not stop the worker.
 */
interface WorkerObserverInterface
{
    public function onWorkerEvent(WorkerEvent $event): void;
}
