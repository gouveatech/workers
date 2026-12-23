<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Control;

use GouveaTech\Workers\Contract\MonotonicClockInterface;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Event\WorkerEvent;
use GouveaTech\Workers\Event\WorkerEventType;
use GouveaTech\Workers\Internal\Time;
use GouveaTech\Workers\Runtime\HrtimeClock;

/**
 * Publishes the worker's statistics to the control directory for workers:status. Lifecycle changes are
 * written at once; job and idle events at most once per interval, so a busy worker does not write per job.
 */
final class ControlDirectoryObserver implements WorkerObserverInterface
{
    private const IMMEDIATE = [
        WorkerEventType::STARTED,
        WorkerEventType::CONNECTION_FAILED,
        WorkerEventType::RECONNECTED,
        WorkerEventType::STOPPING,
        WorkerEventType::STOPPED,
    ];

    private ?int $lastWrite = null;

    /** @param list<string> $queues */
    public function __construct(
        private readonly ControlDirectory $directory,
        private readonly array $queues = [],
        private readonly ?string $mode = null,
        private readonly int $intervalMilliseconds = 1_000,
        private readonly MonotonicClockInterface $clock = new HrtimeClock(),
    ) {
    }

    public function onWorkerEvent(WorkerEvent $event): void
    {
        $now = $this->clock->milliseconds();
        if (!in_array($event->type, self::IMMEDIATE, true) && $this->lastWrite !== null
            && $now - $this->lastWrite < $this->intervalMilliseconds) {
            return;
        }
        $this->lastWrite = $now;
        $state = $event->stats->toArray();
        unset($state['worker_id']);
        $pid = getmypid();
        $this->directory->writeState($event->workerId(), $state + [
            'pid' => $pid === false ? null : $pid,
            'mode' => $this->mode,
            'queues' => $this->queues,
            'last_event' => $event->type->value,
            'stop_reason' => $event->reason?->value,
            'updated_at_ms' => Time::milliseconds($event->occurredAt),
        ]);
    }
}
