<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Event;

use DateTimeImmutable;

final class SupervisorEvent
{
    public function __construct(
        public readonly SupervisorEventType $type,
        public readonly string $supervisorId,
        public readonly DateTimeImmutable $occurredAt,
        public readonly ?int $slot = null,
        public readonly ?string $workerId = null,
        public readonly ?int $pid = null,
        public readonly ?int $exitCode = null,
        public readonly ?int $delayMilliseconds = null,
        public readonly ?string $reason = null,
        public readonly ?string $errorType = null,
    ) {
    }

    /** @return array<string, int|string> context safe to log */
    public function context(): array
    {
        $context = [
            'event' => $this->type->value,
            'supervisor_id' => $this->supervisorId,
            'occurred_at' => $this->occurredAt->format('Y-m-d\TH:i:s.v\Z'),
        ];
        foreach ([
            'slot' => $this->slot,
            'worker_id' => $this->workerId,
            'pid' => $this->pid,
            'exit_code' => $this->exitCode,
            'delay_ms' => $this->delayMilliseconds,
            'reason' => $this->reason,
            'error_type' => $this->errorType,
        ] as $key => $value) {
            if ($value !== null) {
                $context[$key] = $value;
            }
        }

        return $context;
    }
}
