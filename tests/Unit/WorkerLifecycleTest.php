<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\Contract\ClockInterface;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Event\WorkerEvent;
use GouveaTech\Workers\Exception\WorkerException;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\Tests\Support\WorkerSlot;
use GouveaTech\Workers\Tests\Support\FakeResources;
use GouveaTech\Workers\Tests\Support\FakeTime;
use GouveaTech\Workers\Runtime\WorkerRuntime;
use GouveaTech\Workers\Worker;
use GouveaTech\Workers\WorkerExitCode;
use GouveaTech\Workers\WorkerMode;
use GouveaTech\Workers\WorkerOptions;
use GouveaTech\Workers\WorkerState;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class WorkerLifecycleTest extends TestCase
{
    public function testRunOnceProcessesExactlyOneJobAndReportsTheFullLifecycle(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        $handlers = $this->recording($seen);
        $queue->push(new Message('test.record', ['n' => 1]), $build->time->now());
        $queue->push(new Message('test.record', ['n' => 2]), $build->time->now());

        $worker = $build->build($queue, $handlers);
        self::assertSame(WorkerState::CREATED, $worker->state());
        $result = $worker->runOnce();

        self::assertSame(StopReason::JOB_PROCESSED, $result->reason);
        self::assertSame(WorkerExitCode::STOPPED, $result->exitCode());
        self::assertSame(WorkerMode::ONCE, $result->mode);
        self::assertSame([1], $seen);
        self::assertSame(1, $queue->count('ready'));
        self::assertSame(1, $result->stats->jobsProcessed);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(WorkerState::STOPPED, $worker->state());
        self::assertSame(['worker.started', 'worker.job_completed', 'worker.stopping', 'worker.stopped'], $build->observer->types());
        self::assertSame([], $build->time->sleeps);
    }

    public function testOnceAndDrainStopOnEmptyQueuesWithoutWaiting(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        $worker = $build->build($queue, $this->recording($seen));

        self::assertSame(StopReason::QUEUES_EMPTY, $worker->runOnce()->reason);
        self::assertSame(StopReason::QUEUES_EMPTY, $worker->drain()->reason);
        self::assertSame([], $build->time->sleeps);
        self::assertSame([], $seen);
    }

    public function testDrainEmptiesEveryConfiguredQueueThenStops(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        foreach (['emails', 'reports', 'default'] as $index => $name) {
            for ($n = 1; $n <= 3; $n++) {
                $queue->push(new Message('test.record', ['n' => $index * 10 + $n], $name), $build->time->now());
            }
        }
        $queue->push(new Message('test.record', ['n' => 99], 'ignored'), $build->time->now());

        $result = $build->build($queue, $this->recording($seen), new WorkerOptions(['emails', 'reports', 'default']))->drain();

        self::assertSame(StopReason::QUEUES_EMPTY, $result->reason);
        self::assertSame([1, 2, 3, 11, 12, 13, 21, 22, 23], $seen, 'priority order drains the first queue first');
        self::assertSame(9, $result->stats->jobsCompleted);
        self::assertSame(1, $queue->count('ready'), 'a queue the worker was not configured for is never touched');
        self::assertSame([], $build->time->sleeps);
    }

    public function testIdleWaitBacksOffExponentiallyWithoutBusyPollingUntilTheIdleLimit(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        $options = new WorkerOptions(maxIdleSeconds: 5, idleMinMilliseconds: 100, idleMaxMilliseconds: 1_600);

        $result = $build->build($queue, $this->recording($seen), $options)->run();

        self::assertSame(StopReason::MAX_IDLE, $result->reason);
        self::assertSame(WorkerExitCode::STOPPED, $result->exitCode());
        self::assertSame([100, 200, 400, 800, 1_600, 1_600, 300], $build->time->sleeps, 'capped doubling, last wait trimmed to the limit');
        self::assertSame(5_000, $result->stats->idleMilliseconds);
        self::assertCount(7, array_filter($build->observer->types(), static fn (string $type): bool => $type === 'worker.idle'));
    }

    public function testIdleBackoffRestartsAfterAJobArrives(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        $build->time->onSleep = function (int $count) use ($queue, $build): void {
            if ($count === 3) {
                $queue->push(new Message('test.record', ['n' => 7]), $build->time->now());
            }
        };
        $options = new WorkerOptions(maxJobs: 1, maxIdleSeconds: 60, idleMinMilliseconds: 100, idleMaxMilliseconds: 1_000);

        $result = $build->build($queue, $this->recording($seen), $options)->run();

        self::assertSame(StopReason::MAX_JOBS, $result->reason);
        self::assertSame([7], $seen);
        self::assertSame([100, 200, 400], $build->time->sleeps);
    }

    public function testAStopRequestDuringAnIdleWaitEndsTheWorkerAtOnce(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        $build->time->onSleep = static function (int $count, StopToken $token): void {
            if ($count === 2) {
                $token->request();
            }
        };

        $result = $build->build($queue, $this->recording($seen), new WorkerOptions(maxIdleSeconds: 60))->run();

        self::assertSame(StopReason::STOP_REQUESTED, $result->reason);
        self::assertCount(2, $build->time->sleeps);
    }

    public function testAStopRequestedDuringAJobLetsThatJobFinishAndReservesNoOther(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $token = new StopToken();
        $finished = [];
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context, array $payload) use ($token, &$finished): void {
                $token->request();
                $finished[] = $payload['n'];
            },
        )]);
        foreach ([1, 2, 3] as $n) {
            $queue->push(new Message('test.record', ['n' => $n]), $build->time->now());
        }

        $result = $build->build($queue, $handlers, new WorkerOptions(maxIdleSeconds: 60))->run($token);

        self::assertSame(StopReason::STOP_REQUESTED, $result->reason);
        self::assertSame([1], $finished);
        self::assertSame(2, $queue->total(), 'the finished job was acknowledged (deleted), the others remain');
        self::assertSame(2, $queue->count('ready'));
        self::assertSame(1, $result->stats->jobsCompleted);
    }

    public function testJobLimitRecyclesTheWorker(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        foreach (range(1, 5) as $n) {
            $queue->push(new Message('test.record', ['n' => $n]), $build->time->now());
        }

        $result = $build->build($queue, $this->recording($seen), new WorkerOptions(maxJobs: 3, maxIdleSeconds: 60))->run();

        self::assertSame(StopReason::MAX_JOBS, $result->reason);
        self::assertSame(WorkerExitCode::RECYCLE, $result->exitCode());
        self::assertSame([1, 2, 3], $seen);
        self::assertSame(2, $queue->count('ready'));
    }

    public function testRuntimeLimitIsCheckedBetweenJobsAndNeverInterruptsOne(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $finished = [];
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context, array $payload) use ($time, &$finished): void {
                $time->advance(4_000);
                $finished[] = $payload['n'];
            },
        )]);
        foreach (range(1, 5) as $n) {
            $queue->push(new Message('test.record', ['n' => $n]), $build->time->now());
        }

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 30, maxRuntimeSeconds: 10, maxIdleSeconds: 60))->run();

        self::assertSame(StopReason::MAX_RUNTIME, $result->reason);
        self::assertSame(WorkerExitCode::RECYCLE, $result->exitCode());
        self::assertSame([1, 2, 3], $finished, 'the third job started at 8 s and ran to completion past the 10 s limit');
        self::assertSame(2, $queue->total());
    }

    public function testMemoryLimitRecyclesTheWorkerBetweenJobs(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $resources = $build->resources;
        $finished = [];
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context, array $payload) use ($resources, &$finished): void {
                $resources->memory += 64 * 1_048_576;
                $finished[] = $payload['n'];
            },
        )]);
        foreach (range(1, 5) as $n) {
            $queue->push(new Message('test.record', ['n' => $n]), $build->time->now());
        }

        $result = $build->build($queue, $handlers, new WorkerOptions(maxMemoryBytes: 128 * 1_048_576, maxIdleSeconds: 60))->run();

        self::assertSame(StopReason::MAX_MEMORY, $result->reason);
        self::assertSame(WorkerExitCode::RECYCLE, $result->exitCode());
        self::assertSame([1, 2], $finished);
        self::assertSame(2, $build->resources->collections, 'garbage is collected after each job');
    }

    public function testConsecutiveFailuresStopTheWorkerAndASuccessResetsTheStreak(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context, array $payload): void {
                if ($payload['fail'] === true) {
                    throw new RuntimeException('synthetic failure with secret-value-123');
                }
            },
        )]);
        foreach ([true, true, false, true, true, true, false] as $fail) {
            $queue->push(new Message('test.record', ['fail' => $fail]), $build->time->now());
        }

        $result = $build->build($queue, $handlers, new WorkerOptions(maxConsecutiveFailures: 3, maxIdleSeconds: 60), new ExponentialRetryPolicy(1, 0, 0, 0.0))
            ->run();

        self::assertSame(StopReason::MAX_CONSECUTIVE_FAILURES, $result->reason);
        self::assertSame(WorkerExitCode::FAILURE_LIMIT, $result->exitCode());
        self::assertSame(6, $result->stats->jobsProcessed);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(5, $result->stats->jobsDeadLettered);
        self::assertSame(RuntimeException::class, $result->stats->lastErrorType);
        self::assertSame(1, $queue->count('ready'));
    }

    public function testFailingJobsAreRetriedWithBackoffThenDeadLettered(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $attempts = [];
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context) use (&$attempts): void {
                $attempts[] = $context->attempt();
                throw new RuntimeException('always fails');
            },
        )]);
        $message = new Message('test.record', ['n' => 1]);
        $queue->push($message, $build->time->now());

        $result = $build->build(
            $queue,
            $handlers,
            new WorkerOptions(maxJobs: 3, maxIdleSeconds: 60, idleMinMilliseconds: 500, idleMaxMilliseconds: 500),
            new ExponentialRetryPolicy(3, 2, 60, 0.0),
        )->run();

        self::assertSame([1, 2, 3], $attempts);
        self::assertSame(StopReason::MAX_JOBS, $result->reason);
        self::assertSame(2, $result->stats->jobsRetried);
        self::assertSame(1, $result->stats->jobsDeadLettered);
        self::assertSame(['status' => 'failed', 'attempt' => 3], $queue->row($message->id));
        self::assertSame(
            ['worker.job_retry_scheduled', 'worker.job_retry_scheduled', 'worker.job_dead_lettered'],
            array_values(array_filter($build->observer->types(), static fn (string $type): bool => str_starts_with($type, 'worker.job_'))),
        );
        self::assertSame(12, intdiv(array_sum($build->time->sleeps), 500), 'waits 2 s then 4 s for the retries, in 500 ms idle steps');
    }

    public function testEventsAndStatisticsNeverCarryPayloadsTokensOrExceptionMessages(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context, array $payload): void {
                if ($payload['fail'] === true) {
                    throw new RuntimeException('database password is hunter2-synthetic');
                }
            },
        )]);
        $queue->push(new Message('test.record', ['fail' => false, 'card' => '4111-synthetic-secret'], metadata: ['token' => 'meta-secret']), $build->time->now());
        $queue->push(new Message('test.record', ['fail' => true, 'card' => '4111-synthetic-secret']), $build->time->now());
        $queue->failConnects = 1;

        $result = $build->build($queue, $handlers, new WorkerOptions(reconnectBaseMilliseconds: 10))->drain();

        $dump = json_encode(array_map(static fn (WorkerEvent $event): array => $event->context() + $event->stats->toArray(), $build->observer->events))
            . json_encode($result->stats->toArray());
        foreach (['4111-synthetic-secret', 'meta-secret', 'hunter2-synthetic', 's3cr3t', 'db.internal', 'Connection refused'] as $secret) {
            self::assertStringNotContainsString($secret, $dump);
        }
        self::assertDoesNotMatchRegularExpression('/[a-f0-9]{48}/', $dump, 'no lease owner token');
        self::assertStringContainsString('PDOException', $dump, 'only the exception class is reported');
    }

    public function testAFailingObserverIsCountedAndDoesNotStopTheWorker(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $seen = [];
        $queue->push(new Message('test.record', ['n' => 1]), $build->time->now());
        $broken = new class implements WorkerObserverInterface {
            public function onWorkerEvent(WorkerEvent $event): void
            {
                throw new RuntimeException('observer is down');
            }
        };

        $result = $build->build($queue, $this->recording($seen), observers: [$broken])->drain();

        self::assertSame([1], $seen);
        self::assertSame(StopReason::QUEUES_EMPTY, $result->reason);
        self::assertGreaterThanOrEqual(3, $result->stats->observerFailures);
    }

    public function testAWorkerCannotBeStartedAgainWhileItRuns(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $nested = [];
        $slot = new WorkerSlot();
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function () use ($slot, &$nested): void {
                try {
                    $slot->worker?->runOnce();
                } catch (WorkerException $refused) {
                    $nested[] = $refused->getMessage();
                }
            },
        )]);
        $queue->push(new Message('test.record'), $build->time->now());
        $slot->worker = $build->build($queue, $handlers);

        $result = $slot->worker->runOnce();

        self::assertSame(['This worker is already running.'], $nested);
        self::assertSame(1, $result->stats->jobsCompleted);
    }

    public function testAnInitializationFailureStillClosesTheWorkerAndAllowsAnotherRun(): void
    {
        $time = new FakeTime();
        $clock = new class($time) implements ClockInterface {
            public bool $fail = true;

            public function __construct(private readonly FakeTime $time)
            {
            }

            public function now(): \DateTimeImmutable
            {
                if ($this->fail) {
                    $this->fail = false;
                    throw new RuntimeException('synthetic clock failure');
                }

                return $this->time->now();
            }
        };
        $worker = new Worker(
            new SqliteQueue(),
            new MapHandlerResolver([]),
            runtime: new WorkerRuntime($clock, $time, $time, new FakeResources()),
            workerId: 'init-failure',
        );

        $failed = $worker->runOnce();

        self::assertSame(StopReason::UNEXPECTED_FAILURE, $failed->reason);
        self::assertSame(1, $failed->stats->unexpectedFailures);
        self::assertSame(RuntimeException::class, $failed->stats->lastErrorType);
        self::assertSame(WorkerState::STOPPED, $worker->state());
        self::assertSame(StopReason::QUEUES_EMPTY, $worker->runOnce()->reason, 'the same worker can be started again');
    }

    public function testStatisticsTrackDurationsAndTheWorkerCanRunAgainWithFreshCounters(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context, array $payload) use ($time): void {
                $time->advance(is_int($payload['ms'] ?? null) ? $payload['ms'] : 0);
            },
        )]);
        foreach ([30, 70] as $ms) {
            $queue->push(new Message('test.record', ['ms' => $ms]), $build->time->now());
        }
        $worker = $build->build($queue, $handlers);

        $first = $worker->drain()->stats;
        $queue->push(new Message('test.record', ['ms' => 5]), $build->time->now());
        $second = $worker->drain()->stats;

        self::assertSame(100, $first->busyMilliseconds);
        self::assertSame(70, $first->longestJobMilliseconds);
        self::assertSame(70, $first->lastJobMilliseconds);
        self::assertSame(2, $first->jobsCompleted);
        self::assertSame(1, $second->jobsCompleted);
        self::assertSame(5, $second->busyMilliseconds);
        self::assertSame('test-worker', $second->workerId);
        self::assertNotNull($second->startedAt);
    }

    /** @param list<int> $seen */
    private function recording(array &$seen): MapHandlerResolver
    {
        return new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context, array $payload) use (&$seen): void {
                $seen[] = is_int($payload['n'] ?? null) ? $payload['n'] : 0;
            },
        )]);
    }
}
