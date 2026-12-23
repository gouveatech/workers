<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Workers\Contract\SupervisorObserverInterface;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Event\SupervisorEvent;
use GouveaTech\Workers\Event\WorkerEvent;

final class RecordingObserver implements WorkerObserverInterface, SupervisorObserverInterface
{
    /** @var list<WorkerEvent> */
    public array $events = [];

    /** @var list<SupervisorEvent> */
    public array $supervisorEvents = [];

    public function onWorkerEvent(WorkerEvent $event): void
    {
        $this->events[] = $event;
    }

    public function onSupervisorEvent(SupervisorEvent $event): void
    {
        $this->supervisorEvents[] = $event;
    }

    /** @return list<string> */
    public function types(): array
    {
        return array_map(static fn (WorkerEvent $event): string => $event->type->value, $this->events);
    }

    /** @return list<string> */
    public function supervisorTypes(): array
    {
        return array_map(static fn (SupervisorEvent $event): string => $event->type->value, $this->supervisorEvents);
    }
}
