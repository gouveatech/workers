<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

use GouveaTech\Workers\Contract\StopSourceInterface;

/**
 * A cooperative stop request owned by one worker or supervisor. Signal handlers and polled sources set it;
 * the loop checks it between jobs and while waiting. It never interrupts a running handler: long handlers may
 * read isRequested() to finish early on their own terms.
 */
final class StopToken
{
    private ?StopReason $reason = null;

    /** @var list<StopSourceInterface> */
    private array $sources = [];

    /** @param iterable<StopSourceInterface> $sources */
    public function __construct(iterable $sources = [])
    {
        foreach ($sources as $source) {
            $this->addSource($source);
        }
    }

    public function addSource(StopSourceInterface $source): void
    {
        $this->sources[] = $source;
    }

    /** The first request wins; later requests keep the original reason. */
    public function request(StopReason $reason = StopReason::STOP_REQUESTED): void
    {
        $this->reason ??= $reason;
    }

    /**
     * Whether a stop was requested; polls the sources, so consecutive calls can differ.
     *
     * @phpstan-impure
     */
    public function isRequested(): bool
    {
        if ($this->reason !== null) {
            return true;
        }
        foreach ($this->sources as $source) {
            $reason = $source->check();
            if ($reason !== null) {
                $this->request($reason);

                return true;
            }
        }

        return false;
    }

    public function reason(): ?StopReason
    {
        return $this->reason;
    }
}
