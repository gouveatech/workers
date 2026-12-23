<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

use GouveaTech\Queues\Exception\InvalidMessageException;
use GouveaTech\Queues\QueueNames;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;

/**
 * Validated, immutable worker configuration. A limit of 0 means "no limit". Every limit is cooperative: it is
 * checked between jobs and never interrupts a running handler. Hard limits are PHP's memory_limit and the
 * supervisor's graceful timeout, which ends a process that does not stop in time.
 */
final class WorkerOptions
{
    public const MAX_QUEUES = 32;
    public const MIN_MEMORY_LIMIT_BYTES = 8_388_608;
    private const MAX_DURATION_SECONDS = 2_678_400;

    /** @var non-empty-list<string> */
    public readonly array $queues;

    /** @var array<string, int<1, 1000>> */
    public readonly array $weights;

    /**
     * @param array<array-key, mixed> $queues
     * @param array<array-key, mixed> $weights queue name => weight from 1 to 1000; only with QueueOrder::WEIGHTED
     */
    public function __construct(
        array $queues = ['default'],
        public readonly QueueOrder $order = QueueOrder::PRIORITY,
        array $weights = [],
        public readonly int $leaseSeconds = 60,
        public readonly int $maxJobs = 0,
        public readonly int $maxRuntimeSeconds = 0,
        public readonly int $maxMemoryBytes = 0,
        public readonly int $maxConsecutiveFailures = 0,
        public readonly int $maxIdleSeconds = 0,
        public readonly int $idleMinMilliseconds = 100,
        public readonly int $idleMaxMilliseconds = 5_000,
        public readonly int $reconnectAttempts = 5,
        public readonly int $reconnectBaseMilliseconds = 500,
        public readonly int $reconnectMaxMilliseconds = 30_000,
        public readonly float $jitterRatio = 0.2,
        public readonly bool $collectGarbage = true,
    ) {
        $this->queues = self::validateQueues($queues);
        $this->weights = self::validateWeights($weights, $this->queues, $order);
        self::range('Lease duration', $leaseSeconds, 1, 86_400);
        self::range('Maximum jobs', $maxJobs, 0, 1_000_000_000);
        self::range('Maximum runtime', $maxRuntimeSeconds, 0, self::MAX_DURATION_SECONDS);
        if ($maxMemoryBytes !== 0 && $maxMemoryBytes < self::MIN_MEMORY_LIMIT_BYTES) {
            throw new InvalidWorkerConfigurationException('Maximum memory must be 0 or at least 8 MiB.');
        }
        self::range('Maximum consecutive failures', $maxConsecutiveFailures, 0, 1_000_000);
        self::range('Maximum idle time', $maxIdleSeconds, 0, self::MAX_DURATION_SECONDS);
        self::range('Minimum idle wait', $idleMinMilliseconds, 1, 60_000);
        self::range('Maximum idle wait', $idleMaxMilliseconds, $idleMinMilliseconds, 300_000);
        self::range('Reconnection attempts', $reconnectAttempts, 0, 1_000);
        self::range('Reconnection base delay', $reconnectBaseMilliseconds, 1, 60_000);
        self::range('Reconnection maximum delay', $reconnectMaxMilliseconds, $reconnectBaseMilliseconds, 600_000);
        if (!is_finite($jitterRatio) || $jitterRatio < 0.0 || $jitterRatio > 0.5) {
            throw new InvalidWorkerConfigurationException('Jitter ratio must be between 0 and 0.5.');
        }
    }

    /** @return int<1, 1000> */
    public function weightOf(string $queue): int
    {
        return $this->weights[$queue] ?? 1;
    }

    /**
     * @param array<array-key, mixed> $queues
     * @return non-empty-list<string>
     */
    private static function validateQueues(array $queues): array
    {
        if ($queues === [] || count($queues) > self::MAX_QUEUES || !array_is_list($queues)) {
            throw new InvalidWorkerConfigurationException('A worker needs a list of 1 to 32 queues.');
        }
        $validated = [];
        foreach ($queues as $queue) {
            if (!is_string($queue)) {
                throw new InvalidWorkerConfigurationException('Queue names must be strings.');
            }
            try {
                QueueNames::assertValid($queue);
            } catch (InvalidMessageException) {
                throw new InvalidWorkerConfigurationException('Queue names must use 1 to 63 safe ASCII characters.');
            }
            if (in_array($queue, $validated, true)) {
                throw new InvalidWorkerConfigurationException('Each queue may appear only once.');
            }
            $validated[] = $queue;
        }

        return $validated;
    }

    /**
     * @param array<array-key, mixed> $weights
     * @param non-empty-list<string> $queues
     * @return array<string, int<1, 1000>>
     */
    private static function validateWeights(array $weights, array $queues, QueueOrder $order): array
    {
        if ($weights !== [] && $order !== QueueOrder::WEIGHTED) {
            throw new InvalidWorkerConfigurationException('Queue weights apply only to the weighted queue order.');
        }
        $validated = [];
        foreach ($weights as $queue => $weight) {
            if (!is_string($queue) || !in_array($queue, $queues, true)) {
                throw new InvalidWorkerConfigurationException('Every weight must name a configured queue.');
            }
            if (!is_int($weight) || $weight < 1 || $weight > 1000) {
                throw new InvalidWorkerConfigurationException('Queue weights must be integers from 1 to 1000.');
            }
            $validated[$queue] = $weight;
        }

        return $validated;
    }

    private static function range(string $name, int $value, int $minimum, int $maximum): void
    {
        if ($value < $minimum || $value > $maximum) {
            throw new InvalidWorkerConfigurationException($name . ' must be between ' . $minimum . ' and ' . $maximum . '.');
        }
    }
}
