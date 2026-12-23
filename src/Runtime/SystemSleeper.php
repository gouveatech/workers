<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Runtime;

use GouveaTech\Workers\Contract\SleeperInterface;
use GouveaTech\Workers\StopToken;

/**
 * Sleeps in short slices and checks the stop token between them, so a stop request ends the wait within one
 * slice. The process is blocked in usleep(), not spinning: an idle worker uses no CPU while it waits.
 */
final class SystemSleeper implements SleeperInterface
{
    public function __construct(private readonly int $sliceMilliseconds = 100)
    {
        if ($sliceMilliseconds < 1 || $sliceMilliseconds > 1_000) {
            throw new \InvalidArgumentException('Sleep slices must be between 1 and 1000 milliseconds.');
        }
    }

    public function sleep(int $milliseconds, StopToken $token): void
    {
        $deadline = hrtime(true) + max(0, $milliseconds) * 1_000_000;
        while (!$token->isRequested()) {
            $remaining = intdiv($deadline - hrtime(true), 1_000);
            if ($remaining <= 0) {
                return;
            }
            usleep(min($remaining, $this->sliceMilliseconds * 1_000));
        }
    }
}
