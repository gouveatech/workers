<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Recovery;

use DateTimeImmutable;
use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\DriverMode;
use GouveaTech\Queues\Envelope;
use GouveaTech\Queues\EnqueueResult;
use GouveaTech\Queues\Exception\LeaseOwnershipException;
use GouveaTech\Queues\FailureRecord;
use GouveaTech\Queues\Lease;
use GouveaTech\Workers\Internal\Diagnostics;
use Throwable;

/**
 * Delegates every call to the real driver and remembers which operation failed, so the worker can tell an
 * infrastructure failure from a handler failure and know whether an acknowledgement, retry or dead-letter
 * write may already have been applied. A lost lease (LeaseOwnershipException) is ownership, not
 * infrastructure, and is not recorded. Nothing is retried here.
 */
final class TrackingDriver implements QueueDriverInterface
{
    private ?DriverFailure $failure = null;
    private ?Throwable $operationFailure = null;

    public function __construct(private readonly QueueDriverInterface $driver)
    {
    }

    public function failure(): ?DriverFailure
    {
        return $this->failure;
    }

    public function reset(): void
    {
        $this->failure = null;
        $this->operationFailure = null;
    }

    public function mode(): DriverMode
    {
        return $this->track(DriverOperation::MODE, fn (): DriverMode => $this->driver->mode());
    }

    public function enqueue(Envelope $envelope): EnqueueResult
    {
        return $this->track(DriverOperation::ENQUEUE, fn (): EnqueueResult => $this->driver->enqueue($envelope));
    }

    public function reserve(
        string $queue,
        string $ownerToken,
        DateTimeImmutable $now,
        DateTimeImmutable $leaseUntil,
        ?string $messageId = null,
    ): ?Lease {
        return $this->track(
            DriverOperation::RESERVE,
            fn (): ?Lease => $this->driver->reserve($queue, $ownerToken, $now, $leaseUntil, $messageId),
        );
    }

    public function acknowledge(Lease $lease, DateTimeImmutable $now): void
    {
        $this->track(DriverOperation::ACKNOWLEDGE, function () use ($lease, $now): void {
            $this->driver->acknowledge($lease, $now);
        });
    }

    public function renew(Lease $lease, DateTimeImmutable $leaseUntil, DateTimeImmutable $now): Lease
    {
        return $this->track(DriverOperation::RENEW, fn (): Lease => $this->driver->renew($lease, $leaseUntil, $now));
    }

    public function release(Lease $lease, DateTimeImmutable $availableAt, FailureRecord $failure, DateTimeImmutable $now): void
    {
        $this->track(DriverOperation::RELEASE, function () use ($lease, $availableAt, $failure, $now): void {
            $this->driver->release($lease, $availableAt, $failure, $now);
        });
    }

    public function fail(Lease $lease, FailureRecord $failure, DateTimeImmutable $now): void
    {
        $this->track(DriverOperation::FAIL, function () use ($lease, $failure, $now): void {
            $this->driver->fail($lease, $failure, $now);
        });
    }

    public function recoverExpired(DateTimeImmutable $now, int $maxAttempts): int
    {
        return $this->track(DriverOperation::RECOVER, fn (): int => $this->driver->recoverExpired($now, $maxAttempts));
    }

    public function listFailed(string $queue = 'default', int $limit = 100): array
    {
        return $this->track(DriverOperation::LIST_FAILED, fn (): array => $this->driver->listFailed($queue, $limit));
    }

    public function retryFailed(string $messageId, DateTimeImmutable $availableAt, string $queue = 'default'): bool
    {
        return $this->track(
            DriverOperation::RETRY_FAILED,
            fn (): bool => $this->driver->retryFailed($messageId, $availableAt, $queue),
        );
    }

    /**
     * @template T
     * @param \Closure(): T $operation
     * @return T
     */
    private function track(DriverOperation $name, \Closure $operation): mixed
    {
        // QueueProcessor may catch an exception thrown by JobContext::renewLease() as a handler failure and
        // then attempt release/fail, or the handler may catch it and return so QueueProcessor attempts ack.
        // Once a driver call is uncertain, no later call on this connection may mutate the same delivery.
        if ($this->operationFailure !== null) {
            throw $this->operationFailure;
        }
        try {
            return $operation();
        } catch (LeaseOwnershipException $lost) {
            $this->operationFailure = $lost;
            throw $lost;
        } catch (Throwable $failure) {
            $this->failure ??= new DriverFailure($name, Diagnostics::typeOf($failure));
            $this->operationFailure = $failure;
            throw $failure;
        }
    }
}
