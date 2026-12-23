<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Events;

use GouveaTech\Workers\Contract\SupervisorObserverInterface;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Event\SupervisorEvent;
use GouveaTech\Workers\Event\WorkerEvent;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Publishes WorkerEvent and SupervisorEvent objects through a PSR-14 dispatcher, such as gouveatech/events. */
final class EventDispatcherObserver implements WorkerObserverInterface, SupervisorObserverInterface
{
    public function __construct(private readonly EventDispatcherInterface $dispatcher)
    {
    }

    public function onWorkerEvent(WorkerEvent $event): void
    {
        $this->dispatcher->dispatch($event);
    }

    public function onSupervisorEvent(SupervisorEvent $event): void
    {
        $this->dispatcher->dispatch($event);
    }
}
