<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Selection;

use GouveaTech\Workers\Contract\QueueSelectionInterface;

/** Strict priority: the first queue with work always wins, so a busy first queue starves the others. */
final class PriorityQueueSelection implements QueueSelectionInterface
{
    /** @param non-empty-list<string> $queues */
    public function __construct(private readonly array $queues)
    {
    }

    public function nextRound(): array
    {
        return $this->queues;
    }
}
