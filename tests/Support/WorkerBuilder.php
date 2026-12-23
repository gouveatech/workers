<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\RetryPolicyInterface;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\Runtime\WorkerRuntime;
use GouveaTech\Workers\Worker;
use GouveaTech\Workers\WorkerOptions;

/** Deterministic worker wiring for tests: fake time, no jitter, fake memory, recorded events. */
final class WorkerBuilder
{
    public readonly FakeTime $time;
    public readonly FakeResources $resources;
    public readonly FixedJitter $jitter;
    public readonly RecordingObserver $observer;

    public function __construct(?FakeTime $time = null, ?FixedJitter $jitter = null)
    {
        $this->time = $time ?? new FakeTime();
        $this->resources = new FakeResources();
        $this->jitter = $jitter ?? new FixedJitter();
        $this->observer = new RecordingObserver();
    }

    public function runtime(): WorkerRuntime
    {
        return new WorkerRuntime($this->time, $this->time, $this->time, $this->resources, $this->jitter);
    }

    /**
     * @param list<object> $guards
     * @param list<object> $observers
     */
    public function build(
        ConnectionFactoryInterface $connections,
        HandlerResolverInterface $handlers,
        WorkerOptions $options = new WorkerOptions(),
        ?RetryPolicyInterface $retryPolicy = null,
        ?JobMiddlewarePipeline $middleware = null,
        array $guards = [],
        array $observers = [],
        string $workerId = 'test-worker',
    ): Worker {
        return new Worker(
            $connections,
            $handlers,
            $options,
            $retryPolicy ?? new ExponentialRetryPolicy(3, 1, 60, 0.0),
            $middleware,
            $this->runtime(),
            $guards,
            array_merge([$this->observer], $observers),
            $workerId,
        );
    }
}
