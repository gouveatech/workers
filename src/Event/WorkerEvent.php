<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Event;

use DateTimeImmutable;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\WorkerStats;

/**
 * An immutable worker event. It carries identifiers, counters and exception class names only: never message
 * payloads, metadata, lease tokens, connection strings or exception messages.
 */
final class WorkerEvent
{
    public function __construct(
        public readonly WorkerEventType $type,
        public readonly DateTimeImmutable $occurredAt,
        public readonly WorkerStats $stats,
        public readonly ?string $queue = null,
        public readonly ?string $messageId = null,
        public readonly ?int $attempt = null,
        public readonly ?int $durationMilliseconds = null,
        public readonly ?string $errorType = null,
        public readonly ?string $operation = null,
        public readonly ?StopReason $reason = null,
    ) {
    }

    public function workerId(): string
    {
        return $this->stats->workerId;
    }

    /** @return array<string, int|string> context safe to log */
    public function context(): array
    {
        $context = [
            'event' => $this->type->value,
            'worker_id' => $this->stats->workerId,
            'occurred_at' => $this->occurredAt->format('Y-m-d\TH:i:s.v\Z'),
        ];
        foreach ([
            'queue' => $this->queue,
            'message_id' => $this->messageId,
            'attempt' => $this->attempt,
            'duration_ms' => $this->durationMilliseconds,
            'error_type' => $this->errorType,
            'operation' => $this->operation,
            'reason' => $this->reason?->value,
        ] as $key => $value) {
            if ($value !== null) {
                $context[$key] = $value;
            }
        }

        return $context;
    }
}
