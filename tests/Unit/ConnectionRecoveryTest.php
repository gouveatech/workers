<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Exception\QueueDriverException;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Queues\Retry\ExponentialRetryPolicy;
use GouveaTech\Workers\Event\WorkerEvent;
use GouveaTech\Workers\Lease\LeaseHeartbeat;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\FaultyDriver;
use GouveaTech\Workers\Tests\Support\FixedJitter;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\WorkerExitCode;
use GouveaTech\Workers\WorkerOptions;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConnectionRecoveryTest extends TestCase
{
    public function testAnAcknowledgementThatFailedBeforeBeingAppliedIsNeverRetriedAndTheMessageComesBack(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $drivers = $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('acknowledge');
        });
        $runs = [];
        $handlers = $this->handlers($runs);
        $message = new Message('test.job');
        $queue->push($message, $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5, maxJobs: 2, maxIdleSeconds: 60,
            reconnectBaseMilliseconds: 50, idleMaxMilliseconds: 1_000))->run();

        self::assertSame([1, 2], $runs, 'the uncertain delivery is delivered again after its lease expires');
        self::assertSame(1, $this->first($drivers)->calls['acknowledge'], 'the failed acknowledgement was attempted once');
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertSame(1, $result->stats->reconnects);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(0, $queue->total());
        self::assertSame(2, $queue->connects);
        $uncertain = $this->event($build->observer->events, 'worker.outcome_uncertain');
        self::assertSame('acknowledge', $uncertain->operation);
        self::assertSame(QueueDriverException::class, $uncertain->errorType);
    }

    public function testAnAcknowledgementAppliedBeforeTheConnectionBrokeIsReportedUncertainAndNotRedelivered(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('acknowledge', 1, true);
        });
        $runs = [];
        $message = new Message('test.job');
        $queue->push($message, $build->time->now());

        $result = $build->build($queue, $this->handlers($runs), new WorkerOptions(leaseSeconds: 5, reconnectBaseMilliseconds: 50))->drain();

        self::assertSame([1], $runs);
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertSame(0, $queue->total(), 'the write had been applied: nothing to deliver again');
        self::assertSame(StopReason::QUEUES_EMPTY, $result->reason);
    }

    public function testAHandlerCannotCauseAnotherDriverWriteAfterAnUncertainRenewal(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $drivers = $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('renew', 1, true);
        });
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use (&$runs): void {
                $runs[] = $context->attempt();
                if ($context->attempt() === 1) {
                    try {
                        $context->renewLease(5);
                    } catch (QueueDriverException) {
                        // A handler may catch the transport error and return. The pending acknowledgement must
                        // still be blocked because the connection's last operation has an uncertain outcome.
                    }
                }
            },
        )]);
        $queue->push(new Message('test.job'), $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5, maxJobs: 2, maxIdleSeconds: 60,
            reconnectBaseMilliseconds: 50, idleMaxMilliseconds: 1_000))->run();

        self::assertSame([1, 2], $runs, 'the message returns only after the applied lease expires');
        self::assertSame(1, $this->first($drivers)->calls['renew']);
        self::assertSame(0, $this->first($drivers)->calls['acknowledge'] ?? 0, 'no acknowledgement follows the uncertain renewal');
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertSame('renew', $this->event($build->observer->events, 'worker.outcome_uncertain')->operation);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(0, $queue->total());
    }

    public function testAReleaseThatAppliedBeforeTheConnectionBrokeIsNotRepeated(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $drivers = $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('release', 1, true);
        });
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use (&$runs): void {
                $runs[] = $context->attempt();
                if ($context->attempt() === 1) {
                    throw new RuntimeException('retry after synthetic failure');
                }
            },
        )]);
        $message = new Message('test.job');
        $queue->push($message, $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(maxJobs: 2, maxIdleSeconds: 60,
            reconnectBaseMilliseconds: 50, idleMaxMilliseconds: 1_000))->run();

        self::assertSame([1, 2], $runs);
        self::assertSame(1, $this->first($drivers)->calls['release']);
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(0, $queue->total());
    }

    public function testADeadLetterWriteThatAppliedBeforeTheConnectionBrokeIsNotRepeated(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $drivers = $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('fail', 1, true);
        });
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use (&$runs): void {
                $runs[] = $context->attempt();
                throw new RuntimeException('permanent synthetic failure');
            },
        )]);
        $message = new Message('test.job');
        $queue->push($message, $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(reconnectBaseMilliseconds: 50),
            new ExponentialRetryPolicy(1, 0, 0, 0.0))->drain();

        self::assertSame([1], $runs);
        self::assertSame(1, $this->first($drivers)->calls['fail']);
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertSame('fail', $this->event($build->observer->events, 'worker.outcome_uncertain')->operation);
        self::assertSame(['status' => 'failed', 'attempt' => 1], $queue->row($message->id));
    }

    public function testADeadLetterWriteThatFailedBeforeApplyingReturnsThroughLeaseRecovery(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $drivers = $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('fail');
        });
        $build->time->onSleep = static function (int $count, StopToken $token) use ($build): void {
            if ($count === 1) {
                $build->time->advance(5_000);
            }
        };
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use (&$runs): void {
                $runs[] = $context->attempt();
                throw new RuntimeException('synthetic failure before dead-letter');
            },
        )]);
        $message = new Message('test.job');
        $queue->push($message, $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5, reconnectBaseMilliseconds: 50,
            idleMaxMilliseconds: 1_000), new ExponentialRetryPolicy(2, 0, 0, 0.0))->drain();

        self::assertSame([1, 2], $runs, 'the first failure remains leased until recovery; the next attempt dead-letters it');
        self::assertSame(1, $this->first($drivers)->calls['fail']);
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertSame(['status' => 'failed', 'attempt' => 2], $queue->row($message->id));
    }

    public function testARetryWriteThatFailedLeavesTheMessageToLeaseRecovery(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('release');
        });
        $runs = [];
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use (&$runs): void {
                $runs[] = $context->attempt();
                if ($context->attempt() === 1) {
                    throw new RuntimeException('first attempt fails');
                }
            },
        )]);
        $message = new Message('test.job');
        $queue->push($message, $build->time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5, maxJobs: 2, maxIdleSeconds: 60,
            reconnectBaseMilliseconds: 50, idleMaxMilliseconds: 1_000))->run();

        self::assertSame([1, 2], $runs);
        self::assertSame(1, $result->stats->uncertainOutcomes);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(0, $queue->total());
    }

    public function testARenewalAndRetryLostToTheConnectionAreUncertainToo(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('renew');
            $first->failNext('release');
        });
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use ($time): void {
                if ($context->attempt() === 1) {
                    (new LeaseHeartbeat($context, 5, 1, $time))->renewNow();
                }
            },
        )]);
        $queue->push(new Message('test.job'), $time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5, maxJobs: 2, maxIdleSeconds: 60,
            reconnectBaseMilliseconds: 50, idleMaxMilliseconds: 1_000))->run();

        self::assertSame('renew', $this->event($build->observer->events, 'worker.outcome_uncertain')->operation);
        self::assertSame(1, $result->stats->jobsCompleted);
        self::assertSame(0, $queue->total());
    }

    public function testInitialConnectionFailuresBackOffExponentiallyWithJitterThenRecover(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder(jitter: new FixedJitter(1));
        $runs = [];
        $queue->failConnects = 3;
        $queue->push(new Message('test.job'), $build->time->now());

        $result = $build->build($queue, $this->handlers($runs), new WorkerOptions(reconnectBaseMilliseconds: 100,
            reconnectMaxMilliseconds: 300, jitterRatio: 0.2))->drain();

        self::assertSame([120, 240, 300], $build->time->sleeps, '100, 200, 400 capped at 300, each plus 20 % jitter, never above the cap');
        self::assertSame(3, $result->stats->connectionFailures);
        self::assertSame(0, $result->stats->reconnects, 'the first connection is not a reconnection');
        self::assertSame([1], $runs);
        self::assertSame(4, $queue->connects);
        self::assertSame('connect', $this->event($build->observer->events, 'worker.connection_failed')->operation);
        self::assertSame(\PDOException::class, $result->stats->lastErrorType);
    }

    public function testAFailureBeforeAnyJobWasReservedReconnectsWithAFreshConnection(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $this->faulty($queue, static function (FaultyDriver $first): void {
            $first->failNext('recover');
        });
        $runs = [];
        $queue->push(new Message('test.job'), $build->time->now());

        $result = $build->build($queue, $this->handlers($runs), new WorkerOptions(reconnectBaseMilliseconds: 50))->drain();

        self::assertSame([1], $runs);
        self::assertSame(0, $result->stats->uncertainOutcomes, 'no job was reserved, so nothing is uncertain');
        self::assertSame(1, $result->stats->reconnects);
        self::assertSame(2, $queue->connects);
        self::assertContains('worker.reconnected', $build->observer->types());
    }

    public function testAPermanentFailureExhaustsTheAttemptsAndIsReportedNotMasked(): void
    {
        $queue = new SqliteQueue(false);
        $build = new WorkerBuilder();
        $runs = [];

        $result = $build->build($queue, $this->handlers($runs), new WorkerOptions(reconnectAttempts: 3,
            reconnectBaseMilliseconds: 100, reconnectMaxMilliseconds: 1_000))->run();

        self::assertSame(StopReason::CONNECTION_UNAVAILABLE, $result->reason);
        self::assertSame(WorkerExitCode::UNAVAILABLE, $result->exitCode());
        self::assertSame([100, 200, 400], $build->time->sleeps, 'every connection opened, every operation failed: no endless loop');
        self::assertSame(4, $queue->connects);
        self::assertSame(QueueDriverException::class, $result->stats->lastErrorType);
        self::assertSame(4, $result->stats->connectionFailures);
    }

    public function testAStopRequestDuringTheReconnectionWaitEndsTheWorker(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $runs = [];
        $queue->failConnects = 10;
        $build->time->onSleep = static function (int $count, StopToken $token): void {
            $token->request();
        };

        $result = $build->build($queue, $this->handlers($runs))->run();

        self::assertSame(StopReason::STOP_REQUESTED, $result->reason);
        self::assertCount(1, $build->time->sleeps);
        self::assertSame(1, $queue->connects);
    }

    public function testZeroReconnectionAttemptsFailsFast(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $runs = [];
        $queue->failConnects = 1;

        $result = $build->build($queue, $this->handlers($runs), new WorkerOptions(reconnectAttempts: 0))->run();

        self::assertSame(StopReason::CONNECTION_UNAVAILABLE, $result->reason);
        self::assertSame([], $build->time->sleeps);
    }

    public function testAFailureThatIsNotTheDriversIsCountedWithoutReconnecting(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $runs = [];
        $queue->push(new Message('test.job'), $build->time->now());
        $policy = new class implements \GouveaTech\Queues\Contract\RetryPolicyInterface {
            public function maxAttempts(): int
            {
                return 3;
            }

            public function retryAt(\GouveaTech\Queues\Envelope $envelope, \Throwable $failure, \DateTimeImmutable $failedAt): ?\DateTimeImmutable
            {
                throw new \LogicException('broken retry policy');
            }
        };
        $handlers = new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function () use (&$runs): void {
                $runs[] = 1;
                throw new RuntimeException('handler failure');
            },
        )]);

        $result = $build->build($queue, $handlers, new WorkerOptions(), $policy)->runOnce();

        self::assertSame(1, $result->stats->unexpectedFailures);
        self::assertSame(0, $result->stats->reconnects);
        self::assertSame(\LogicException::class, $result->stats->lastErrorType);
        self::assertSame(1, $queue->connects);
    }

    /** @param \ArrayObject<int, FaultyDriver> $drivers */
    private function first(\ArrayObject $drivers): FaultyDriver
    {
        return $drivers[0] ?? throw new \LogicException('No driver was created.');
    }

    /**
     * @param \Closure(FaultyDriver): void $armFirst
     * @return \ArrayObject<int, FaultyDriver>
     */
    private function faulty(SqliteQueue $queue, \Closure $armFirst): \ArrayObject
    {
        /** @var \ArrayObject<int, FaultyDriver> $drivers */
        $drivers = new \ArrayObject();
        $queue->decorate = static function (QueueDriverInterface $driver) use ($drivers, $armFirst): QueueDriverInterface {
            $faulty = new FaultyDriver($driver);
            if (count($drivers) === 0) {
                $armFirst($faulty);
            }
            $drivers[] = $faulty;

            return $faulty;
        };

        return $drivers;
    }

    /** @param list<int> $runs */
    private function handlers(array &$runs): MapHandlerResolver
    {
        return new MapHandlerResolver(['test.job' => new CallbackHandler(
            static function (JobContext $context) use (&$runs): void {
                $runs[] = $context->attempt();
            },
        )]);
    }

    /** @param list<WorkerEvent> $events */
    private function event(array $events, string $type): WorkerEvent
    {
        foreach ($events as $event) {
            if ($event->type->value === $type) {
                return $event;
            }
        }
        self::fail('No ' . $type . ' event was emitted.');
    }
}
