<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Selection;

use GouveaTech\Workers\Contract\QueueSelectionInterface;

/**
 * Smooth weighted round robin. Each round adds every weight to its queue's running score, picks the highest
 * score as first choice and subtracts the total weight from it. Over W rounds (W = sum of weights) each queue
 * is first exactly as many times as its weight, interleaved rather than in bursts. The other queues follow in
 * descending score, so an empty first choice falls through instead of idling the worker.
 */
final class WeightedQueueSelection implements QueueSelectionInterface
{
    /** @var array<string, int> */
    private array $scores = [];
    private readonly int $total;

    /** @param non-empty-array<string, int<1, max>> $weights every queue with its weight, in configured order */
    public function __construct(private readonly array $weights)
    {
        $this->total = array_sum($weights);
        foreach (array_keys($weights) as $queue) {
            $this->scores[$queue] = 0;
        }
    }

    /** @phpstan-impure */
    public function nextRound(): array
    {
        foreach ($this->weights as $queue => $weight) {
            $this->scores[$queue] += $weight;
        }
        $order = array_keys($this->weights);
        $position = array_flip($order);
        usort($order, function (string $left, string $right) use ($position): int {
            return [$this->scores[$right], $position[$left]] <=> [$this->scores[$left], $position[$right]];
        });
        $this->scores[$order[0]] -= $this->total;

        return $order;
    }
}
