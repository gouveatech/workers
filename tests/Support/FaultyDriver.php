<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use DateTimeImmutable;
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\DriverMode;
use GouveaTech\Queues\Envelope;
use GouveaTech\Queues\EnqueueResult;
use GouveaTech\Queues\Exception\QueueDriverException;
use GouveaTech\Queues\FailureRecord;
use GouveaTech\Queues\Lease;

/**
 * Fault injection around a real driver: an armed operation throws QueueDriverException, either before the real
 * call (the write never happened) or after it (the write was applied, then the connection broke).
 */
final class FaultyDriver implements QueueDriverInterface
{
    /** @var array<string, int> */
    public array $calls = [];

    /** @var array<string, array{remaining: int, after: bool}> */
    private array $faults = [];

    public function __construct(private readonly QueueDriverInterface $driver)
    {
    }

    /** Make the next $times calls of $operation fail. */
    public function failNext(string $operation, int $times = 1, bool $afterApplying = false): void
    {
        $this->faults[$operation] = ['remaining' => $times, 'after' => $afterApplying];
    }

    public function mode(): DriverMode
    {
        return $this->driver->mode();
    }

    public function enqueue(Envelope $envelope): EnqueueResult
    {
        return $this->call('enqueue', fn (): EnqueueResult => $this->driver->enqueue($envelope));
    }

    public function reserve(string $queue, string $ownerToken, DateTimeImmutable $now, DateTimeImmutable $leaseUntil, ?string $messageId = null): ?Lease
    {
        return $this->call('reserve', fn (): ?Lease => $this->driver->reserve($queue, $ownerToken, $now, $leaseUntil, $messageId));
    }

    public function acknowledge(Lease $lease, DateTimeImmutable $now): void
    {
        $this->call('acknowledge', function () use ($lease, $now): bool {
            $this->driver->acknowledge($lease, $now);

            return true;
        });
    }

    public function renew(Lease $lease, DateTimeImmutable $leaseUntil, DateTimeImmutable $now): Lease
    {
        return $this->call('renew', fn (): Lease => $this->driver->renew($lease, $leaseUntil, $now));
    }

    public function release(Lease $lease, DateTimeImmutable $availableAt, FailureRecord $failure, DateTimeImmutable $now): void
    {
        $this->call('release', function () use ($lease, $availableAt, $failure, $now): bool {
            $this->driver->release($lease, $availableAt, $failure, $now);

            return true;
        });
    }

    public function fail(Lease $lease, FailureRecord $failure, DateTimeImmutable $now): void
    {
        $this->call('fail', function () use ($lease, $failure, $now): bool {
            $this->driver->fail($lease, $failure, $now);

            return true;
        });
    }

    public function recoverExpired(DateTimeImmutable $now, int $maxAttempts): int
    {
        return $this->call('recover', fn (): int => $this->driver->recoverExpired($now, $maxAttempts));
    }

    public function listFailed(string $queue = 'default', int $limit = 100): array
    {
        return $this->driver->listFailed($queue, $limit);
    }

    public function retryFailed(string $messageId, DateTimeImmutable $availableAt, string $queue = 'default'): bool
    {
        return $this->driver->retryFailed($messageId, $availableAt, $queue);
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function call(string $name, \Closure $operation): mixed
    {
        $this->calls[$name] = ($this->calls[$name] ?? 0) + 1;
        $fault = $this->faults[$name] ?? null;
        if ($fault === null || $fault['remaining'] < 1) {
            return $operation();
        }
        $this->faults[$name]['remaining']--;
        if ($fault['after']) {
            $operation();
        }
        throw new QueueDriverException('Injected connection failure during ' . $name . '.');
    }
}
