<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Queues\Contract\JitterSourceInterface;

/** Returns $sign * magnitude: -1 the lowest, 0 none, 1 the highest jitter. */
final class FixedJitter implements JitterSourceInterface
{
    /** @var list<int> */
    public array $magnitudes = [];

    public function __construct(private readonly int $sign = 0)
    {
    }

    public function offset(int $magnitude): int
    {
        $this->magnitudes[] = $magnitude;

        return $this->sign * $magnitude;
    }
}
