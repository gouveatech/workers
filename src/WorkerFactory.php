<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\RetryPolicyInterface;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\Contract\IsolationGuardInterface;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Runtime\WorkerRuntime;

/** The application's explicit wiring of workers: connection factory, registered handlers, policies and observers. */
final class WorkerFactory
{
    /**
     * @param list<IsolationGuardInterface> $guards
     * @param list<WorkerObserverInterface> $observers
     */
    public function __construct(
        private readonly ConnectionFactoryInterface $connections,
        private readonly HandlerResolverInterface $handlers,
        private readonly ?RetryPolicyInterface $retryPolicy = null,
        private readonly ?JobMiddlewarePipeline $middleware = null,
        private readonly ?WorkerRuntime $runtime = null,
        private readonly array $guards = [],
        private readonly array $observers = [],
    ) {
    }

    /** @param list<WorkerObserverInterface> $observers added after the factory's own observers */
    public function create(WorkerOptions $options, ?string $workerId = null, array $observers = []): Worker
    {
        return new Worker(
            $this->connections,
            $this->handlers,
            $options,
            $this->retryPolicy,
            $this->middleware,
            $this->runtime,
            $this->guards,
            array_merge($this->observers, $observers),
            $workerId,
        );
    }

    public function runtime(): ?WorkerRuntime
    {
        return $this->runtime;
    }
}
