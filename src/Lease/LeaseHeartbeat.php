<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Lease;

use DateTimeImmutable;
use GouveaTech\Queues\JobContext;
use GouveaTech\Workers\Contract\MonotonicClockInterface;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Runtime\HrtimeClock;

/**
 * Cooperative lease renewal for long handlers. PHP runs one handler at a time on one thread, so nothing can
 * renew a lease while a handler blocks; the handler must call beat() between units of work. beat() renews only
 * when the interval has passed, through the official JobContext::renewLease(). When the lease was already lost
 * it throws LeaseOwnershipException: the handler must stop, because another worker may now own the message.
 */
final class LeaseHeartbeat
{
    private int $lastRenewal;
    private ?DateTimeImmutable $deadline = null;
    private int $renewals = 0;

    public function __construct(
        private readonly JobContext $context,
        private readonly int $leaseSeconds,
        private readonly int $intervalSeconds,
        private readonly MonotonicClockInterface $clock = new HrtimeClock(),
    ) {
        if ($leaseSeconds < 2 || $leaseSeconds > 86_400 || $intervalSeconds < 1 || $intervalSeconds >= $leaseSeconds) {
            throw new InvalidWorkerConfigurationException(
                'A lease heartbeat needs a lease of 2 seconds to 24 hours and an interval shorter than the lease.',
            );
        }
        $this->lastRenewal = $clock->milliseconds();
    }

    /** Renew when the interval passed; return the new deadline, or null when no renewal was due yet. */
    public function beat(): ?DateTimeImmutable
    {
        if ($this->clock->milliseconds() - $this->lastRenewal < $this->intervalSeconds * 1000) {
            return null;
        }

        return $this->renewNow();
    }

    public function renewNow(): DateTimeImmutable
    {
        $this->deadline = $this->context->renewLease($this->leaseSeconds);
        $this->lastRenewal = $this->clock->milliseconds();
        $this->renewals++;

        return $this->deadline;
    }

    public function deadline(): ?DateTimeImmutable
    {
        return $this->deadline;
    }

    public function renewals(): int
    {
        return $this->renewals;
    }
}
