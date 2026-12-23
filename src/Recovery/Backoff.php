<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Recovery;

use GouveaTech\Queues\Contract\JitterSourceInterface;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;

/** Exponential delay with bounded jitter; the jitter source is injectable, so tests are deterministic. */
final class Backoff
{
    public function __construct(
        private readonly int $baseMilliseconds,
        private readonly int $maximumMilliseconds,
        private readonly float $jitterRatio,
        private readonly JitterSourceInterface $jitter,
    ) {
        if ($baseMilliseconds < 1 || $maximumMilliseconds < $baseMilliseconds || !is_finite($jitterRatio)
            || $jitterRatio < 0.0 || $jitterRatio > 0.5) {
            throw new InvalidWorkerConfigurationException('Backoff configuration is outside the supported range.');
        }
    }

    /** Delay before attempt $attempt (1 for the first retry), never above the maximum. */
    public function delay(int $attempt): int
    {
        $shift = min(30, max(0, $attempt - 1));
        $delay = min($this->maximumMilliseconds, $this->baseMilliseconds * (2 ** $shift));
        $spread = (int) floor($delay * $this->jitterRatio);

        return max(1, min($this->maximumMilliseconds, $delay + $this->jitter->offset($spread)));
    }
}
