<?php

declare(strict_types=1);

namespace GouveaTech\Workers;

enum QueueOrder: string
{
    /** Always ask the queues in the configured order: a busy first queue can starve the others. */
    case PRIORITY = 'priority';
    /** Rotate the first queue on every round, so each queue is asked first in turn. */
    case ROUND_ROBIN = 'round-robin';
    /** Smooth weighted round robin: over many rounds each queue is asked first in proportion to its weight. */
    case WEIGHTED = 'weighted';
}
