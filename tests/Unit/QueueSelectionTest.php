<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use GouveaTech\Queues\JobContext;
use GouveaTech\Queues\Message;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\QueueOrder;
use GouveaTech\Workers\Selection\PriorityQueueSelection;
use GouveaTech\Workers\Selection\RoundRobinQueueSelection;
use GouveaTech\Workers\Selection\WeightedQueueSelection;
use GouveaTech\Workers\Tests\Support\CallbackHandler;
use GouveaTech\Workers\Tests\Support\MapHandlerResolver;
use GouveaTech\Workers\Tests\Support\SqliteQueue;
use GouveaTech\Workers\Tests\Support\WorkerBuilder;
use GouveaTech\Workers\WorkerId;
use GouveaTech\Workers\WorkerOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueueSelectionTest extends TestCase
{
    public function testPriorityAlwaysAsksTheQueuesInTheConfiguredOrder(): void
    {
        $selection = new PriorityQueueSelection(['high', 'low']);

        for ($round = 0; $round < 3; $round++) {
            self::assertSame(['high', 'low'], $selection->nextRound());
        }
    }

    public function testRoundRobinStartsEachRoundAtTheNextQueue(): void
    {
        $selection = new RoundRobinQueueSelection(['a', 'b', 'c']);

        self::assertSame(['a', 'b', 'c'], $selection->nextRound());
        self::assertSame(['b', 'c', 'a'], $selection->nextRound());
        self::assertSame(['c', 'a', 'b'], $selection->nextRound());
        self::assertSame(['a', 'b', 'c'], $selection->nextRound());
    }

    public function testWeightedSelectionIsProportionalAndInterleaved(): void
    {
        $selection = new WeightedQueueSelection(['a' => 5, 'b' => 1, 'c' => 1]);
        $firsts = [];
        for ($round = 0; $round < 7; $round++) {
            $order = $selection->nextRound();
            self::assertCount(3, array_unique($order), 'every queue is asked once per round');
            $firsts[] = $order[0];
        }

        self::assertSame(['a', 'a', 'b', 'a', 'c', 'a', 'a'], $firsts, 'smooth weighted round robin, not five a in a row');
        self::assertSame(['a' => 5, 'b' => 1, 'c' => 1], array_count_values($firsts));
    }

    public function testRoundRobinWorkerSharesBusyQueuesFairly(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $order = [];
        foreach (range(1, 4) as $n) {
            $queue->push(new Message('test.record', ['q' => 'a'], 'a'), $build->time->now());
            $queue->push(new Message('test.record', ['q' => 'b'], 'b'), $build->time->now());
        }
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context) use (&$order): void {
                $order[] = $context->queue();
            },
        )]);

        $build->build($queue, $handlers, new WorkerOptions(['a', 'b'], QueueOrder::ROUND_ROBIN))->drain();

        self::assertSame(['a', 'b', 'a', 'b', 'a', 'b', 'a', 'b'], $order);
    }

    public function testWeightedWorkerFavoursTheHeavierQueueAndFallsThroughWhenItIsEmpty(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $order = [];
        foreach (range(1, 6) as $n) {
            $queue->push(new Message('test.record', [], 'bulk'), $build->time->now());
        }
        foreach (range(1, 2) as $n) {
            $queue->push(new Message('test.record', [], 'mail'), $build->time->now());
        }
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context) use (&$order): void {
                $order[] = $context->queue();
            },
        )]);

        $build->build($queue, $handlers, new WorkerOptions(['mail', 'bulk'], QueueOrder::WEIGHTED, ['mail' => 1, 'bulk' => 2]))->drain();

        self::assertSame(['bulk', 'mail', 'bulk', 'bulk', 'mail', 'bulk', 'bulk', 'bulk'], $order);
    }

    public function testPriorityWorkerDrainsTheFirstQueueBeforeTheNext(): void
    {
        $queue = new SqliteQueue();
        $build = new WorkerBuilder();
        $order = [];
        $queue->push(new Message('test.record', [], 'low'), $build->time->now());
        $queue->push(new Message('test.record', [], 'high'), $build->time->now());
        $queue->push(new Message('test.record', [], 'high'), $build->time->now());
        $handlers = new MapHandlerResolver(['test.record' => new CallbackHandler(
            static function (JobContext $context) use (&$order): void {
                $order[] = $context->queue();
            },
        )]);

        $build->build($queue, $handlers, new WorkerOptions(['high', 'low']))->drain();

        self::assertSame(['high', 'high', 'low'], $order);
    }

    /** @return iterable<string, array{0: \Closure(): WorkerOptions}> */
    public static function invalidOptions(): iterable
    {
        yield 'path traversal queue' => [static fn (): WorkerOptions => new WorkerOptions(queues: ['../etc/passwd'])];
        yield 'queue with space' => [static fn (): WorkerOptions => new WorkerOptions(queues: ['a b'])];
        yield 'queue with NUL' => [static fn (): WorkerOptions => new WorkerOptions(queues: ["jobs\0x"])];
        yield 'non-ASCII queue' => [static fn (): WorkerOptions => new WorkerOptions(queues: ['filá'])];
        yield 'queue too long' => [static fn (): WorkerOptions => new WorkerOptions(queues: [str_repeat('q', 64)])];
        yield 'shell metacharacters' => [static fn (): WorkerOptions => new WorkerOptions(queues: ['a;rm -rf'])];
        yield 'no queue' => [static fn (): WorkerOptions => new WorkerOptions(queues: [])];
        yield 'duplicate queue' => [static fn (): WorkerOptions => new WorkerOptions(queues: ['a', 'a'])];
        yield 'not a list' => [static fn (): WorkerOptions => new WorkerOptions(queues: ['x' => 'a'])];
        yield 'non-string queue' => [static fn (): WorkerOptions => new WorkerOptions(queues: [1])];
        yield 'too many queues' => [static fn (): WorkerOptions => new WorkerOptions(queues: array_map(static fn (int $n): string => 'q' . $n, range(1, 33)))];
        yield 'weights without weighted order' => [static fn (): WorkerOptions => new WorkerOptions(weights: ['default' => 2])];
        yield 'weight of unknown queue' => [static fn (): WorkerOptions => new WorkerOptions(order: QueueOrder::WEIGHTED, weights: ['other' => 2])];
        yield 'zero weight' => [static fn (): WorkerOptions => new WorkerOptions(order: QueueOrder::WEIGHTED, weights: ['default' => 0])];
        yield 'huge weight' => [static fn (): WorkerOptions => new WorkerOptions(order: QueueOrder::WEIGHTED, weights: ['default' => 1001])];
        yield 'non-integer weight' => [static fn (): WorkerOptions => new WorkerOptions(order: QueueOrder::WEIGHTED, weights: ['default' => '2'])];
        yield 'zero lease' => [static fn (): WorkerOptions => new WorkerOptions(leaseSeconds: 0)];
        yield 'lease over a day' => [static fn (): WorkerOptions => new WorkerOptions(leaseSeconds: 86_401)];
        yield 'negative job limit' => [static fn (): WorkerOptions => new WorkerOptions(maxJobs: -1)];
        yield 'tiny memory limit' => [static fn (): WorkerOptions => new WorkerOptions(maxMemoryBytes: 1_024)];
        yield 'idle max below min' => [static fn (): WorkerOptions => new WorkerOptions(idleMinMilliseconds: 500, idleMaxMilliseconds: 100)];
        yield 'zero idle wait' => [static fn (): WorkerOptions => new WorkerOptions(idleMinMilliseconds: 0)];
        yield 'negative reconnect attempts' => [static fn (): WorkerOptions => new WorkerOptions(reconnectAttempts: -1)];
        yield 'reconnect max below base' => [static fn (): WorkerOptions => new WorkerOptions(reconnectBaseMilliseconds: 1_000, reconnectMaxMilliseconds: 10)];
        yield 'jitter above half' => [static fn (): WorkerOptions => new WorkerOptions(jitterRatio: 0.9)];
        yield 'jitter not finite' => [static fn (): WorkerOptions => new WorkerOptions(jitterRatio: NAN)];
    }

    /** @param \Closure(): WorkerOptions $create */
    #[DataProvider('invalidOptions')]
    public function testHostileOrInconsistentOptionsAreRejected(\Closure $create): void
    {
        $this->expectException(InvalidWorkerConfigurationException::class);
        $create();
    }

    public function testWorkerIdsArePathSafe(): void
    {
        foreach (['../evil', 'a/b', 'a\\b', 'UPPER', '-leading', '', str_repeat('a', 64), "id\0", 'a b', 'a;b', '_all'] as $hostile) {
            self::assertFalse(WorkerId::isValid($hostile), $hostile);
        }
        self::assertTrue(WorkerId::isValid('emails-1'));
        self::assertMatchesRegularExpression('/\Aworker-[a-f0-9]{12}\z/', WorkerId::generate());
        $this->expectException(InvalidWorkerConfigurationException::class);
        WorkerId::assertValid('../evil');
    }
}
