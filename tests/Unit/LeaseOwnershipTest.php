<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use GouveaTech\Queues\Exception\LeaseOwnershipException;
use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Lease\LeaseHeartbeat;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\Tests\Support\WorkerSlot;
use GouveaTech\Workers\Worker;
use GouveaTech\Workers\WorkerOptions;
use PHPUnit\Framework\TestCase;

final class LeaseOwnershipTest extends TestCase
{
    public function testACooperativeHeartbeatKeepsALongJobOwnedUntilItIsAcknowledged(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $renewals = 0;
        $handlers = new MapHandlerResolver(['test.long' => new CallbackHandler(
            static function (JobContext $context) use ($time, &$renewals): void {
                $heartbeat = new LeaseHeartbeat($context, 10, 4, $time);
                for ($step = 0; $step < 5; $step++) {
                    $time->advance(3_000);
                    $heartbeat->beat();
                }
                $renewals = $heartbeat->renewals();
            },
        )]);
        $queue->push(new Message('test.long'), $time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 10))->runOnce();

        self::assertSame(1, $result->stats->jobsCompleted, 'acknowledged at 15 s although the first lease ended at 10 s');
        self::assertSame(2, $renewals);
        self::assertSame(0, $queue->total());
    }

    public function testABlockingHandlerThatOutlivesItsLeaseIsNeverAcknowledgedAndIsDeliveredAgain(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $attempts = [];
        $handlers = new MapHandlerResolver(['test.block' => new CallbackHandler(
            static function (JobContext $context) use ($time, &$attempts): void {
                $attempts[] = $context->attempt();
                if ($context->attempt() === 1) {
                    $time->advance(6_000);
                }
            },
        )]);
        $message = new Message('test.block');
        $queue->push($message, $time->now());
        $worker = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5));

        $first = $worker->runOnce();
        $rowAfterLoss = $queue->row($message->id);
        $second = $worker->runOnce();

        self::assertSame(1, $first->stats->leasesLost);
        self::assertSame(0, $first->stats->jobsCompleted);
        self::assertSame('leased', $rowAfterLoss['status'] ?? null, 'the refused acknowledgement deleted nothing');
        self::assertContains('worker.lease_lost', $build->observer->types());
        self::assertSame([1, 2], $attempts, 'at least once: the expired delivery runs again');
        self::assertSame(1, $second->stats->jobsCompleted);
        self::assertSame(0, $queue->total());
    }

    public function testWhenAnotherWorkerRecoversTheLeaseOnlyThatWorkerAcknowledges(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $calls = [];
        $other = new WorkerSlot();
        $handlers = new MapHandlerResolver(['test.shared' => new CallbackHandler(
            static function (JobContext $context) use ($time, &$calls, $other): void {
                $calls[] = $context->attempt();
                if ($context->attempt() === 1 && $other->worker !== null) {
                    $time->advance(6_000);
                    $other->worker->runOnce();
                }
            },
        )]);
        $message = new Message('test.shared');
        $queue->push($message, $time->now());
        $other->worker = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5), workerId: 'worker-b');
        $first = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5), workerId: 'worker-a');

        $result = $first->runOnce();

        self::assertSame([1, 2], $calls);
        self::assertSame(1, $result->stats->leasesLost, 'worker A could not acknowledge a message it no longer owns');
        self::assertSame(0, $queue->total(), 'worker B acknowledged it exactly once');
    }

    public function testTheHeartbeatTellsAHandlerThatItLostItsLease(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $time = $build->time;
        $lost = [];
        $handlers = new MapHandlerResolver(['test.lost' => new CallbackHandler(
            static function (JobContext $context) use ($time, &$lost): void {
                $heartbeat = new LeaseHeartbeat($context, 5, 2, $time);
                $time->advance(6_000);
                try {
                    $heartbeat->beat();
                } catch (LeaseOwnershipException $exception) {
                    $lost[] = $context->attempt();
                    throw $exception;
                }
            },
        )]);
        $queue->push(new Message('test.lost'), $time->now());

        $result = $build->build($queue, $handlers, new WorkerOptions(leaseSeconds: 5))->runOnce();

        self::assertSame([1], $lost);
        self::assertSame(StopReason::JOB_PROCESSED, $result->reason);
        self::assertSame(1, $result->stats->leasesLost, 'the retry write was refused as well: the lease is gone');
        self::assertSame(0, $result->stats->jobsRetried);
    }

    public function testAHeartbeatIntervalMustBeShorterThanTheLease(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $errors = [];
        $handlers = new MapHandlerResolver(['test.bad' => new CallbackHandler(
            static function (JobContext $context) use (&$errors): void {
                try {
                    new LeaseHeartbeat($context, 10, 10);
                } catch (InvalidWorkerConfigurationException $invalid) {
                    $errors[] = $invalid::class;
                }
            },
        )]);
        $queue->push(new Message('test.bad'), $build->time->now());

        $build->build($queue, $handlers)->runOnce();

        self::assertSame([InvalidWorkerConfigurationException::class], $errors);
    }
}
