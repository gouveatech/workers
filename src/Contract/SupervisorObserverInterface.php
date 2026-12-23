<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Workers\Event\SupervisorEvent;

/** Receives supervisor events; an observer that throws is counted and does not stop the supervisor. */
interface SupervisorObserverInterface
{
    public function onSupervisorEvent(SupervisorEvent $event): void;
}
