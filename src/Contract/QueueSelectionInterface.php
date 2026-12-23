<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

/** Decides, for each reservation round, the order in which the worker asks its queues for a job. */
interface QueueSelectionInterface
{
    /**
     * Implementations may keep state between rounds (round robin, weights): call it once per round.
     *
     * @return non-empty-list<string> every configured queue exactly once, first choice first
     */
    public function nextRound(): array;
}
