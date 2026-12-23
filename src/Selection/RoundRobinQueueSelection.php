<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Selection;

use GouveaTech\Workers\Contract\QueueSelectionInterface;

/** Each round starts at the next queue; the rest follow, so an empty first choice never wastes the round. */
final class RoundRobinQueueSelection implements QueueSelectionInterface
{
    private int $start = 0;

    /** @param non-empty-list<string> $queues */
    public function __construct(private readonly array $queues)
    {
    }

    /** @phpstan-impure */
    public function nextRound(): array
    {
        $count = count($this->queues);
        $start = $this->start;
        $this->start = ($this->start + 1) % $count;
        $order = [$this->queues[$start]];
        for ($offset = 1; $offset < $count; $offset++) {
            $order[] = $this->queues[($start + $offset) % $count];
        }

        return $order;
    }
}
