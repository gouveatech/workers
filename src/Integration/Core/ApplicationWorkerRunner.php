<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Core;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\Worker;
use GouveaTech\Workers\WorkerMode;
use GouveaTech\Workers\WorkerResult;

/**
 * Runs a worker inside one Core WORKER execution scope of a booted application. Each job then runs in its own
 * JOB scope through Queues' CoreExecutionMiddleware, nested in the worker scope, and the worker scope is
 * closed when the worker stops, on every exit path.
 */
final class ApplicationWorkerRunner
{
    public function __construct(private readonly Application $application)
    {
    }

    public function run(Worker $worker, WorkerMode $mode = WorkerMode::CONTINUOUS, ?StopToken $token = null): WorkerResult
    {
        $result = $this->application->run(
            WorkUnitType::WORKER,
            static fn (): WorkerResult => $worker->execute($mode, $token),
            'worker:' . $worker->id(),
        );
        if (!$result instanceof WorkerResult) {
            throw new \LogicException('The worker did not return a result.');
        }

        return $result;
    }
}
