<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

use DateTimeImmutable;
use GouveaTech\Queues\Contract\HandlerResolverInterface;
use GouveaTech\Queues\Contract\RetryPolicyInterface;
use GouveaTech\Queues\Exception\LeaseOwnershipException;
use GouveaTech\Queues\Middleware\JobMiddlewarePipeline;
use GouveaTech\Queues\ProcessingResult;
use GouveaTech\Queues\ProcessingStatus;
use GouveaTech\Queues\QueueProcessor;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use GouveaTech\Workers\Contract\IsolationGuardInterface;
use GouveaTech\Workers\Contract\QueueSelectionInterface;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Event\WorkerEvent;
use GouveaTech\Workers\Event\WorkerEventType;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Exception\IsolationBreachException;
use GouveaTech\Workers\Exception\WorkerException;
use GouveaTech\Workers\Internal\Diagnostics;
use GouveaTech\Workers\Recovery\Backoff;
use GouveaTech\Workers\Recovery\DriverOperation;
use GouveaTech\Workers\Recovery\TrackingDriver;
use GouveaTech\Workers\Runtime\WorkerRuntime;
use GouveaTech\Workers\Selection\QueueSelectionFactory;
use Throwable;

/**
 * A long-running consumer of GouveaTech Queues. Each delivery goes through the public QueueProcessor of
 * Queues, which reserves with an owner token, runs the handler, then acknowledges, schedules a retry or
 * dead-letters it. The worker adds the loop around it: queue selection, idle backoff, limits, cooperative
 * stop, connection recovery, isolation checks, statistics and events.
 *
 * Delivery is at least once. A message whose acknowledgement could not be confirmed is never acknowledged
 * again by this worker: its lease expires and Queues delivers it again.
 */
final class Worker
{
    private const ROUND_EMPTY = 0;
    private const ROUND_JOB = 1;
    private const ROUND_CONNECTION_LOST = 2;

    private readonly string $workerId;
    private readonly RetryPolicyInterface $retryPolicy;
    private readonly JobMiddlewarePipeline $middleware;
    private readonly WorkerRuntime $runtime;
    private readonly QueueSelectionInterface $selection;
    private readonly Backoff $idleBackoff;
    private readonly Backoff $reconnectBackoff;

    /** @var list<IsolationGuardInterface> */
    private readonly array $guards;

    /** @var list<WorkerObserverInterface> */
    private readonly array $observers;

    private WorkerState $state = WorkerState::CREATED;
    private bool $running = false;
    private ?TrackingDriver $driver = null;
    private ?QueueProcessor $processor = null;
    private int $driverFailureStreak = 0;
    private ?DateTimeImmutable $startedAt = null;
    private int $startedMonotonic = 0;

    /** @var array<string, int> */
    private array $counters = [];
    private ?string $lastErrorType = null;

    /**
     * @param iterable<mixed> $guards IsolationGuardInterface instances checked before the first job and after each job
     * @param iterable<mixed> $observers WorkerObserverInterface instances
     */
    public function __construct(
        private readonly ConnectionFactoryInterface $connections,
        private readonly HandlerResolverInterface $handlers,
        private readonly WorkerOptions $options = new WorkerOptions(),
        ?RetryPolicyInterface $retryPolicy = null,
        ?JobMiddlewarePipeline $middleware = null,
        ?WorkerRuntime $runtime = null,
        iterable $guards = [],
        iterable $observers = [],
        ?string $workerId = null,
    ) {
        $this->workerId = $workerId ?? WorkerId::generate();
        WorkerId::assertValid($this->workerId);
        $this->retryPolicy = $retryPolicy ?? new ExponentialRetryPolicy();
        $this->middleware = $middleware ?? new JobMiddlewarePipeline([]);
        $this->runtime = $runtime ?? new WorkerRuntime();
        $validatedGuards = [];
        foreach ($guards as $guard) {
            if (!$guard instanceof IsolationGuardInterface) {
                throw new InvalidWorkerConfigurationException('Every isolation guard must implement IsolationGuardInterface.');
            }
            $validatedGuards[] = $guard;
        }
        $this->guards = $validatedGuards;
        $validatedObservers = [];
        foreach ($observers as $observer) {
            if (!$observer instanceof WorkerObserverInterface) {
                throw new InvalidWorkerConfigurationException('Every worker observer must implement WorkerObserverInterface.');
            }
            $validatedObservers[] = $observer;
        }
        $this->observers = $validatedObservers;
        $this->selection = QueueSelectionFactory::fromOptions($this->options);
        $this->idleBackoff = new Backoff(
            $this->options->idleMinMilliseconds,
            $this->options->idleMaxMilliseconds,
            $this->options->jitterRatio,
            $this->runtime->jitter,
        );
        $this->reconnectBackoff = new Backoff(
            $this->options->reconnectBaseMilliseconds,
            $this->options->reconnectMaxMilliseconds,
            $this->options->jitterRatio,
            $this->runtime->jitter,
        );
        $this->resetCounters();
    }

    public function id(): string
    {
        return $this->workerId;
    }

    public function options(): WorkerOptions
    {
        return $this->options;
    }

    public function state(): WorkerState
    {
        return $this->state;
    }

    /** Consume until a stop request or a limit. */
    public function run(?StopToken $token = null): WorkerResult
    {
        return $this->execute(WorkerMode::CONTINUOUS, $token);
    }

    /** Process at most one job. */
    public function runOnce(?StopToken $token = null): WorkerResult
    {
        return $this->execute(WorkerMode::ONCE, $token);
    }

    /** Process jobs until every queue is empty. */
    public function drain(?StopToken $token = null): WorkerResult
    {
        return $this->execute(WorkerMode::DRAIN, $token);
    }

    public function execute(WorkerMode $mode, ?StopToken $token = null): WorkerResult
    {
        if ($this->running) {
            throw new WorkerException('This worker is already running.');
        }
        $this->running = true;
        $reason = StopReason::UNEXPECTED_FAILURE;
        try {
            $token ??= new StopToken();
            $this->resetCounters();
            $this->lastErrorType = null;
            $this->driverFailureStreak = 0;
            $this->startedAt = null;
            $this->startedMonotonic = 0;
            $this->state = WorkerState::STARTING;
            try {
                $this->startedAt = $this->runtime->clock->now();
                $this->startedMonotonic = $this->runtime->monotonic->milliseconds();
                $this->emit(WorkerEventType::STARTED);
                $reason = $this->loop($mode, $token);
            } catch (Throwable $failure) {
                $this->lastErrorType = Diagnostics::typeOf($failure);
                $this->counters['unexpected']++;
                $reason = StopReason::UNEXPECTED_FAILURE;
            }
            $this->state = WorkerState::STOPPING;
            $this->emit(WorkerEventType::STOPPING, reason: $reason);
            $this->disconnect();
            $this->state = WorkerState::STOPPED;
            $this->emit(WorkerEventType::STOPPED, reason: $reason);
        } finally {
            $this->disconnect();
            $this->state = WorkerState::STOPPED;
            $this->running = false;
        }

        return new WorkerResult($mode, $reason, $this->stats());
    }

    public function stats(): WorkerStats
    {
        $uptime = 0;
        $memory = 0;
        $peakMemory = 0;
        try {
            $uptime = $this->startedAt === null ? 0 : max(0, $this->runtime->monotonic->milliseconds() - $this->startedMonotonic);
        } catch (Throwable $failure) {
            $this->lastErrorType ??= Diagnostics::typeOf($failure);
        }
        try {
            $memory = $this->runtime->resources->memoryUsage();
            $peakMemory = $this->runtime->resources->peakMemoryUsage();
        } catch (Throwable $failure) {
            $this->lastErrorType ??= Diagnostics::typeOf($failure);
        }
        $c = $this->counters;

        return new WorkerStats(
            $this->workerId,
            $this->state,
            $this->startedAt,
            $uptime,
            $c['processed'],
            $c['completed'],
            $c['retried'],
            $c['dead_lettered'],
            $c['leases_lost'],
            $c['uncertain'],
            $c['unexpected'],
            $c['consecutive_failures'],
            $c['connection_failures'],
            $c['reconnects'],
            $c['observer_failures'],
            $c['busy_ms'],
            $c['idle_ms'],
            $c['last_job_ms'],
            $c['longest_job_ms'],
            $memory,
            $peakMemory,
            $this->lastErrorType,
        );
    }

    private function loop(WorkerMode $mode, StopToken $token): StopReason
    {
        if (!$this->establish($token, false)) {
            return $token->reason() ?? StopReason::CONNECTION_UNAVAILABLE;
        }
        if (($breach = $this->checkIsolation()) !== null) {
            return $breach;
        }
        $idleAttempt = 0;
        $idleSince = $this->runtime->monotonic->milliseconds();
        while (true) {
            if ($token->isRequested()) {
                return $token->reason() ?? StopReason::STOP_REQUESTED;
            }
            if (($limit = $this->limitReached()) !== null) {
                return $limit;
            }
            $this->state = WorkerState::PROCESSING;
            $round = $this->processRound($token);
            if ($round === self::ROUND_CONNECTION_LOST) {
                $this->disconnect();
                if (!$this->establish($token, true)) {
                    return $token->reason() ?? StopReason::CONNECTION_UNAVAILABLE;
                }
                continue;
            }
            if ($round === self::ROUND_JOB) {
                $idleAttempt = 0;
                $idleSince = $this->runtime->monotonic->milliseconds();
                if (($breach = $this->checkIsolation()) !== null) {
                    return $breach;
                }
                if ($this->options->collectGarbage) {
                    $this->runtime->resources->collectGarbage();
                }
                if ($mode === WorkerMode::ONCE) {
                    return StopReason::JOB_PROCESSED;
                }
                continue;
            }
            if ($token->isRequested()) {
                return $token->reason() ?? StopReason::STOP_REQUESTED;
            }
            if ($mode !== WorkerMode::CONTINUOUS) {
                return StopReason::QUEUES_EMPTY;
            }
            $now = $this->runtime->monotonic->milliseconds();
            $idleFor = $now - $idleSince;
            if ($this->options->maxIdleSeconds > 0 && $idleFor >= $this->options->maxIdleSeconds * 1000) {
                return StopReason::MAX_IDLE;
            }
            $idleAttempt++;
            $delay = $this->idleBackoff->delay($idleAttempt);
            if ($this->options->maxIdleSeconds > 0) {
                $delay = min($delay, $this->options->maxIdleSeconds * 1000 - $idleFor);
            }
            if ($this->options->maxRuntimeSeconds > 0) {
                $delay = min($delay, max(1, $this->options->maxRuntimeSeconds * 1000 - ($now - $this->startedMonotonic)));
            }
            $this->state = WorkerState::IDLE;
            $delay = max(1, $delay);
            $this->emit(WorkerEventType::IDLE, durationMilliseconds: $delay);
            $this->sleep($delay, $token);
        }
    }

    /** Ask each queue once, in the order of the selection strategy, until one yields a job. */
    private function processRound(StopToken $token): int
    {
        $first = true;
        foreach ($this->selection->nextRound() as $queue) {
            if (!$first && $token->isRequested()) {
                return self::ROUND_EMPTY;
            }
            $first = false;
            $driver = $this->driver;
            $processor = $this->processor;
            if ($driver === null || $processor === null) {
                return self::ROUND_CONNECTION_LOST;
            }
            $driver->reset();
            $started = $this->runtime->monotonic->milliseconds();
            try {
                $result = $processor->processNext($queue);
            } catch (LeaseOwnershipException) {
                $this->recordJob($started, 'leases_lost', false);
                $this->emit(WorkerEventType::LEASE_LOST, queue: $queue, durationMilliseconds: $this->counters['last_job_ms']);

                return self::ROUND_JOB;
            } catch (Throwable $failure) {
                $driverFailure = $driver->failure();
                if ($driverFailure === null) {
                    $this->lastErrorType = Diagnostics::typeOf($failure);
                    $this->recordJob($started, 'unexpected', false);
                    $this->emit(WorkerEventType::UNEXPECTED_FAILURE, queue: $queue, errorType: $this->lastErrorType);

                    return self::ROUND_JOB;
                }
                $this->lastErrorType = $driverFailure->exceptionType;
                $this->counters['connection_failures']++;
                if ($driverFailure->operation->outcomeIsUncertain()) {
                    $this->recordJob($started, 'uncertain', false);
                    $this->emit(
                        WorkerEventType::OUTCOME_UNCERTAIN,
                        queue: $queue,
                        durationMilliseconds: $this->counters['last_job_ms'],
                        errorType: $driverFailure->exceptionType,
                        operation: $driverFailure->operation->value,
                    );
                }
                $this->emit(
                    WorkerEventType::CONNECTION_FAILED,
                    queue: $queue,
                    errorType: $driverFailure->exceptionType,
                    operation: $driverFailure->operation->value,
                );

                return self::ROUND_CONNECTION_LOST;
            }
            $this->driverFailureStreak = 0;
            if ($result === null) {
                continue;
            }
            $this->recordResult($queue, $result, $started);

            return self::ROUND_JOB;
        }

        return self::ROUND_EMPTY;
    }

    private function recordResult(string $queue, ProcessingResult $result, int $started): void
    {
        [$counter, $type] = match ($result->status) {
            ProcessingStatus::COMPLETED => ['completed', WorkerEventType::JOB_COMPLETED],
            ProcessingStatus::RETRY_SCHEDULED => ['retried', WorkerEventType::JOB_RETRY_SCHEDULED],
            ProcessingStatus::DEAD_LETTERED => ['dead_lettered', WorkerEventType::JOB_DEAD_LETTERED],
        };
        $this->recordJob($started, $counter, $result->status === ProcessingStatus::COMPLETED);
        if ($result->failureType !== null) {
            $this->lastErrorType = $result->failureType;
        }
        $this->emit(
            $type,
            queue: $queue,
            messageId: $result->messageId,
            attempt: $result->attempt,
            durationMilliseconds: $this->counters['last_job_ms'],
            errorType: $result->failureType,
        );
    }

    private function recordJob(int $started, string $counter, bool $succeeded): void
    {
        $duration = max(0, $this->runtime->monotonic->milliseconds() - $started);
        $this->counters['processed']++;
        $this->counters[$counter]++;
        $this->counters['busy_ms'] += $duration;
        $this->counters['last_job_ms'] = $duration;
        $this->counters['longest_job_ms'] = max($this->counters['longest_job_ms'], $duration);
        $this->counters['consecutive_failures'] = $succeeded ? 0 : $this->counters['consecutive_failures'] + 1;
    }

    /**
     * Open a connection, waiting with exponential backoff between failures. The streak of driver failures is
     * reset only by a successful queue operation, so a connection that opens but fails on every operation (a
     * missing table, revoked permissions) exhausts the attempts instead of looping forever.
     */
    private function establish(StopToken $token, bool $afterFailure): bool
    {
        if ($afterFailure && !$this->waitBeforeRetry($token)) {
            return false;
        }
        while (true) {
            try {
                $driver = new TrackingDriver($this->connections->connect());
                $this->driver = $driver;
                $this->processor = new QueueProcessor(
                    $driver,
                    $this->handlers,
                    $this->retryPolicy,
                    $this->middleware,
                    $this->runtime->clock,
                    $this->options->leaseSeconds,
                );
                if ($afterFailure) {
                    $this->counters['reconnects']++;
                    $this->emit(WorkerEventType::RECONNECTED);
                }

                return true;
            } catch (Throwable $failure) {
                $this->disconnect();
                $this->lastErrorType = Diagnostics::typeOf($failure);
                $this->counters['connection_failures']++;
                $this->emit(
                    WorkerEventType::CONNECTION_FAILED,
                    errorType: $this->lastErrorType,
                    operation: DriverOperation::CONNECT->value,
                );
            }
            if (!$this->waitBeforeRetry($token)) {
                return false;
            }
        }
    }

    private function waitBeforeRetry(StopToken $token): bool
    {
        $this->driverFailureStreak++;
        if ($this->driverFailureStreak > $this->options->reconnectAttempts || $token->isRequested()) {
            return false;
        }
        $this->state = WorkerState::RECONNECTING;
        $this->sleep($this->reconnectBackoff->delay($this->driverFailureStreak), $token);

        return !$token->isRequested();
    }

    private function sleep(int $milliseconds, StopToken $token): void
    {
        $started = $this->runtime->monotonic->milliseconds();
        $this->runtime->sleeper->sleep($milliseconds, $token);
        $this->counters['idle_ms'] += max(0, $this->runtime->monotonic->milliseconds() - $started);
    }

    private function limitReached(): ?StopReason
    {
        $options = $this->options;
        if ($options->maxJobs > 0 && $this->counters['processed'] >= $options->maxJobs) {
            return StopReason::MAX_JOBS;
        }
        if ($options->maxConsecutiveFailures > 0 && $this->counters['consecutive_failures'] >= $options->maxConsecutiveFailures) {
            return StopReason::MAX_CONSECUTIVE_FAILURES;
        }
        if ($options->maxRuntimeSeconds > 0
            && $this->runtime->monotonic->milliseconds() - $this->startedMonotonic >= $options->maxRuntimeSeconds * 1000) {
            return StopReason::MAX_RUNTIME;
        }
        if ($options->maxMemoryBytes > 0 && $this->runtime->resources->memoryUsage() >= $options->maxMemoryBytes) {
            return StopReason::MAX_MEMORY;
        }

        return null;
    }

    private function checkIsolation(): ?StopReason
    {
        foreach ($this->guards as $guard) {
            try {
                $guard->assertClean();
            } catch (IsolationBreachException $breach) {
                $this->lastErrorType = Diagnostics::typeOf($breach);

                return StopReason::ISOLATION_BREACH;
            }
        }

        return null;
    }

    private function disconnect(): void
    {
        $this->processor = null;
        $this->driver = null;
    }

    private function emit(
        WorkerEventType $type,
        ?string $queue = null,
        ?string $messageId = null,
        ?int $attempt = null,
        ?int $durationMilliseconds = null,
        ?string $errorType = null,
        ?string $operation = null,
        ?StopReason $reason = null,
    ): void {
        if ($this->observers === []) {
            return;
        }
        try {
            $event = new WorkerEvent(
                $type,
                $this->runtime->clock->now(),
                $this->stats(),
                $queue,
                $messageId,
                $attempt,
                $durationMilliseconds,
                $errorType,
                $operation,
                $reason,
            );
        } catch (Throwable $failure) {
            $this->counters['observer_failures']++;
            $this->lastErrorType ??= Diagnostics::typeOf($failure);

            return;
        }
        foreach ($this->observers as $observer) {
            try {
                $observer->onWorkerEvent($event);
            } catch (Throwable) {
                $this->counters['observer_failures']++;
            }
        }
    }

    private function resetCounters(): void
    {
        $this->counters = array_fill_keys([
            'processed', 'completed', 'retried', 'dead_lettered', 'leases_lost', 'uncertain', 'unexpected',
            'consecutive_failures', 'connection_failures', 'reconnects', 'observer_failures', 'busy_ms', 'idle_ms',
            'last_job_ms', 'longest_job_ms',
        ], 0);
    }
}
