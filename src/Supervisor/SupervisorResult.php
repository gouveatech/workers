<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

final class SupervisorResult
{
    public function __construct(
        public readonly SupervisorStopReason $reason,
        public readonly int $launches,
        public readonly int $restarts,
        public readonly int $crashes,
        public readonly int $launchFailures,
        public readonly int $gracefulStops,
        public readonly int $forcedKills,
        public readonly ?string $lastErrorType = null,
    ) {
    }

    public function exitCode(): SupervisorExitCode
    {
        if ($this->reason !== SupervisorStopReason::STOP_REQUESTED) {
            return SupervisorExitCode::SOFTWARE;
        }

        return $this->forcedKills > 0 ? SupervisorExitCode::FORCED : SupervisorExitCode::STOPPED;
    }

    /** @return array<string, int|string|null> */
    public function toArray(): array
    {
        return [
            'reason' => $this->reason->value,
            'exit_code' => $this->exitCode()->value,
            'launches' => $this->launches,
            'restarts' => $this->restarts,
            'crashes' => $this->crashes,
            'launch_failures' => $this->launchFailures,
            'graceful_stops' => $this->gracefulStops,
            'forced_kills' => $this->forcedKills,
            'last_error_type' => $this->lastErrorType,
        ];
    }
}
