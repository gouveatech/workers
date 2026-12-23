<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Selection;

use GouveaTech\Workers\Contract\QueueSelectionInterface;
use GouveaTech\Workers\QueueOrder;
use GouveaTech\Workers\WorkerOptions;

final class QueueSelectionFactory
{
    private function __construct()
    {
    }

    public static function fromOptions(WorkerOptions $options): QueueSelectionInterface
    {
        if ($options->order === QueueOrder::ROUND_ROBIN) {
            return new RoundRobinQueueSelection($options->queues);
        }
        if ($options->order === QueueOrder::WEIGHTED) {
            $weights = [];
            foreach ($options->queues as $queue) {
                $weights[$queue] = $options->weightOf($queue);
            }

            return new WeightedQueueSelection($weights);
        }

        return new PriorityQueueSelection($options->queues);
    }
}
