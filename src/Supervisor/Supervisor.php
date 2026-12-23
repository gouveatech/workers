<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

use GouveaTech\Workers\Contract\ProcessHandleInterface;
use GouveaTech\Workers\Contract\ProcessLauncherInterface;
use GouveaTech\Workers\Contract\SupervisorObserverInterface;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Control\ControlDirectoryStopSource;
use GouveaTech\Workers\Event\SupervisorEvent;
use GouveaTech\Workers\Event\SupervisorEventType;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Exception\WorkerException;
use GouveaTech\Workers\Internal\Diagnostics;
use GouveaTech\Workers\Internal\Time;
use GouveaTech\Workers\Recovery\Backoff;
use GouveaTech\Workers\Runtime\WorkerRuntime;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\WorkerExitCode;
use Throwable;

/**
 * Keeps a fixed number of local worker processes running. A worker that exits is started again: right away
 * after a recycle (exit 75), after the base delay after a clean exit, and with exponential backoff after a
 * crash (any other code). More crashes than the restart limit within the window stop the whole pool.
 *
 * Stopping is coordinated: every worker gets a stop request in the control directory (and SIGTERM on POSIX),
 * finishes its current job, and is terminated only if it is still running after the graceful timeout. The
 * supervisor writes a heartbeat so supervised workers stop on their own if the supervisor dies.
 *
 * This is local process supervision, not distributed orchestration: run one supervisor per host, under
 * systemd, Supervisor or a Windows service when the supervisor itself must survive reboots and crashes.
 */
final class Supervisor
{
    private const HEARTBEAT_INTERVAL_MS = 1_000;

    private readonly WorkerRuntime $runtime;
    private readonly Backoff $backoff;

    /** @var list<SupervisorObserverInterface> */
    private readonly array $observers;

    /** @var array<int, SupervisedSlot> */
    private array $slots = [];

    /** @var list<int> */
    private array $crashTimes = [];

    /** @var array<string, int> */
    private array $counters = [];
    private ?string $lastErrorType = null;
    private ?int $lastHeartbeat = null;
    private ?string $runId = null;
    private bool $running = false;

    /** @param iterable<mixed> $observers SupervisorObserverInterface instances */
    public function __construct(
        private readonly SupervisorOptions $options,
        private readonly ControlDirectory $directory,
        private readonly ProcessLauncherInterface $launcher = new NativeProcessLauncher(),
        ?WorkerRuntime $runtime = null,
        iterable $observers = [],
    ) {
        $this->runtime = $runtime ?? new WorkerRuntime();
        $this->backoff = new Backoff(
            $options->restartBaseMilliseconds,
            $options->restartMaxMilliseconds,
            $options->jitterRatio,
            $this->runtime->jitter,
        );
        $validated = [];
        foreach ($observers as $observer) {
            if (!$observer instanceof SupervisorObserverInterface) {
                throw new InvalidWorkerConfigurationException('Every supervisor observer must implement SupervisorObserverInterface.');
            }
            $validated[] = $observer;
        }
        $this->observers = $validated;
    }

    public function run(?StopToken $token = null): SupervisorResult
    {
        if ($this->running) {
            throw new WorkerException('This supervisor is already running.');
        }
        $lock = SupervisorLock::acquire($this->directory, $this->options->supervisorId);
        $this->running = true;
        $this->lastHeartbeat = null;
        $this->runId = null;
        $this->lastErrorType = null;
        $this->counters = array_fill_keys(
            ['launches', 'restarts', 'crashes', 'launch_failures', 'graceful_stops', 'forced_kills', 'observer_failures'],
            0,
        );
        $this->crashTimes = [];
        $this->slots = [];
        $reason = SupervisorStopReason::UNEXPECTED_FAILURE;
        try {
            try {
                $this->runId = bin2hex(random_bytes(16));
                $token ??= new StopToken();
                $token->addSource(new ControlDirectoryStopSource(
                    $this->directory,
                    $this->options->supervisorId,
                    Time::milliseconds($this->runtime->clock->now()),
                    $this->options->pollMilliseconds,
                    $this->runtime->monotonic,
                ));
                $now = $this->runtime->monotonic->milliseconds();
                for ($slot = 1; $slot <= $this->options->processes; $slot++) {
                    $this->slots[$slot] = new SupervisedSlot($slot, $now);
                }
                $this->emit(SupervisorEventType::STARTED);
                $reason = $this->supervise($token);
            } catch (Throwable $failure) {
                $this->lastErrorType = Diagnostics::typeOf($failure);
                $reason = SupervisorStopReason::UNEXPECTED_FAILURE;
            }
            $this->emit(SupervisorEventType::STOPPING, reason: $reason->value);
            if (!$this->stopAll()) {
                $reason = SupervisorStopReason::UNEXPECTED_FAILURE;
            }
            try {
                $this->directory->removeHeartbeat($this->options->supervisorId);
            } catch (Throwable $failure) {
                $this->lastErrorType = Diagnostics::typeOf($failure);
                $reason = SupervisorStopReason::UNEXPECTED_FAILURE;
            }
        } finally {
            $this->running = false;
            $lock->release();
        }
        $this->emit(SupervisorEventType::STOPPED, reason: $reason->value);

        return new SupervisorResult(
            $reason,
            $this->counters['launches'],
            $this->counters['restarts'],
            $this->counters['crashes'],
            $this->counters['launch_failures'],
            $this->counters['graceful_stops'],
            $this->counters['forced_kills'],
            $this->lastErrorType,
        );
    }

    private function supervise(StopToken $token): SupervisorStopReason
    {
        while (true) {
            $this->heartbeat();
            if ($token->isRequested()) {
                return SupervisorStopReason::STOP_REQUESTED;
            }
            $now = $this->runtime->monotonic->milliseconds();
            foreach ($this->slots as $slot) {
                $handle = $slot->handle;
                if ($handle !== null) {
                    if ($handle->isRunning()) {
                        continue;
                    }
                    if (!$this->handleExit($slot, $handle, $now)) {
                        $this->emit(SupervisorEventType::RESTART_LIMIT_REACHED, slot: $slot->number);

                        return SupervisorStopReason::RESTART_LIMIT;
                    }
                    continue;
                }
                if ($now >= $slot->restartAt && !$token->isRequested() && !$this->launch($slot, $now)) {
                    return SupervisorStopReason::RESTART_LIMIT;
                }
            }
            $this->runtime->sleeper->sleep($this->options->pollMilliseconds, $token);
        }
    }

    /** Record an exit and schedule the restart; false once the crash limit is exceeded. */
    private function handleExit(SupervisedSlot $slot, ProcessHandleInterface $handle, int $now): bool
    {
        $code = $handle->exitCode() ?? 255;
        $workerId = $slot->workerId;
        $this->emit(SupervisorEventType::PROCESS_EXITED, slot: $slot->number, workerId: $workerId, pid: $handle->pid(), exitCode: $code);
        if ($workerId !== null) {
            $this->directory->clearStopRequest($workerId);
        }
        $crashed = $code !== WorkerExitCode::STOPPED->value && $code !== WorkerExitCode::RECYCLE->value;
        $crashes = 0;
        if ($crashed) {
            $this->counters['crashes']++;
            if (!$this->recordCrash($now)) {
                $slot->vacate(PHP_INT_MAX, $slot->crashes + 1);

                return false;
            }
            $crashes = $slot->crashes + 1;
            $delay = $this->backoff->delay($crashes);
        } else {
            $delay = $code === WorkerExitCode::RECYCLE->value ? 0 : $this->options->restartBaseMilliseconds;
        }
        $slot->vacate($now + $delay, $crashes);
        $this->emit(SupervisorEventType::RESTART_SCHEDULED, slot: $slot->number, delayMilliseconds: $delay);

        return true;
    }

    private function recordCrash(int $now): bool
    {
        $windowStart = $now - $this->options->restartWindowSeconds * 1000;
        $this->crashTimes = array_values(array_filter($this->crashTimes, static fn (int $at): bool => $at > $windowStart));
        $this->crashTimes[] = $now;

        return count($this->crashTimes) <= $this->options->maxRestarts;
    }

    private function launch(SupervisedSlot $slot, int $now): bool
    {
        $workerId = $this->options->supervisorId . '-' . $slot->number . '-' . bin2hex(random_bytes(8));
        $notBefore = Time::milliseconds($this->runtime->clock->now());
        $specification = $this->options->worker->withArguments([
            '--worker-id=' . $workerId,
            '--supervisor-id=' . $this->options->supervisorId,
            '--supervisor-timeout=' . $this->options->heartbeatTimeoutSeconds,
            '--supervisor-run-id=' . ($this->runId ?? ''),
            '--not-before=' . $notBefore,
            '--control-dir=' . $this->directory->path(),
        ]);
        try {
            $handle = $this->launcher->launch($specification);
        } catch (Throwable $failure) {
            $this->lastErrorType = Diagnostics::typeOf($failure);
            $this->counters['launch_failures']++;
            $this->counters['crashes']++;
            $this->emit(SupervisorEventType::PROCESS_LAUNCH_FAILED, slot: $slot->number, errorType: $this->lastErrorType);
            if (!$this->recordCrash($now)) {
                $this->emit(SupervisorEventType::RESTART_LIMIT_REACHED, slot: $slot->number);

                return false;
            }
            $slot->vacate($now + $this->backoff->delay($slot->crashes + 1), $slot->crashes + 1);

            return true;
        }
        if ($this->counters['launches'] >= $this->options->processes) {
            $this->counters['restarts']++;
        }
        $this->counters['launches']++;
        $slot->handle = $handle;
        $slot->workerId = $workerId;
        $this->emit(SupervisorEventType::PROCESS_STARTED, slot: $slot->number, workerId: $workerId, pid: $handle->pid());

        return true;
    }

    /** Ask every child to stop, wait up to the graceful timeout, then terminate the rest. */
    private function stopAll(): bool
    {
        $complete = true;
        try {
            $requestedAt = $this->runtime->clock->now();
        } catch (Throwable $failure) {
            $this->rememberFailure($failure);
            $requestedAt = new \DateTimeImmutable();
            $complete = false;
        }
        $pending = [];
        foreach ($this->slots as $slot) {
            $handle = $slot->handle;
            if ($handle === null || $slot->workerId === null) {
                continue;
            }
            try {
                if (!$handle->isRunning()) {
                    $complete = $this->finish($slot, $handle) && $complete;
                    continue;
                }
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
            }
            try {
                $this->directory->requestStop($slot->workerId, $requestedAt);
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
            }
            try {
                $handle->signalStop();
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
            }
            $pending[$slot->number] = $slot;
        }
        try {
            $deadline = $this->runtime->monotonic->milliseconds() + $this->options->gracefulTimeoutSeconds * 1000;
        } catch (Throwable $failure) {
            $this->rememberFailure($failure);
            $deadline = PHP_INT_MIN;
            $complete = false;
        }
        $wait = new StopToken();
        while ($pending !== []) {
            foreach ($pending as $number => $slot) {
                $handle = $slot->handle;
                try {
                    $running = $handle !== null && $handle->isRunning();
                } catch (Throwable $failure) {
                    $this->rememberFailure($failure);
                    $complete = false;
                    continue;
                }
                if (!$running) {
                    $this->counters['graceful_stops']++;
                    if ($handle !== null) {
                        $complete = $this->finish($slot, $handle) && $complete;
                    }
                    unset($pending[$number]);
                }
            }
            try {
                $expired = $this->runtime->monotonic->milliseconds() >= $deadline;
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
                break;
            }
            if ($pending === [] || $expired) {
                break;
            }
            try {
                $this->heartbeat();
                $this->runtime->sleeper->sleep(min(100, $this->options->pollMilliseconds), $wait);
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
                break;
            }
        }
        foreach ($pending as $slot) {
            $handle = $slot->handle;
            if ($handle === null) {
                continue;
            }
            try {
                $handle->kill();
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
            }
            for ($attempt = 0; $attempt < 100; $attempt++) {
                try {
                    if (!$handle->isRunning()) {
                        break;
                    }
                    $this->runtime->sleeper->sleep(50, $wait);
                } catch (Throwable $failure) {
                    $this->rememberFailure($failure);
                    $complete = false;
                    break;
                }
            }
            try {
                if (!$handle->isRunning()) {
                    $this->counters['forced_kills']++;
                    $this->emit(SupervisorEventType::PROCESS_KILLED, slot: $slot->number, workerId: $slot->workerId,
                        pid: $handle->pid());
                } else {
                    $this->lastErrorType ??= WorkerException::class;
                    $complete = false;
                }
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
            }
            $complete = $this->finish($slot, $handle) && $complete;
        }

        return $complete;
    }

    private function finish(SupervisedSlot $slot, ProcessHandleInterface $handle): bool
    {
        $complete = true;
        $workerId = $slot->workerId;
        try {
            $this->emit(SupervisorEventType::PROCESS_EXITED, slot: $slot->number, workerId: $workerId, pid: $handle->pid(),
                exitCode: $handle->exitCode());
        } catch (Throwable $failure) {
            $this->rememberFailure($failure);
            $complete = false;
        }
        if ($workerId !== null) {
            try {
                $this->directory->clearStopRequest($workerId);
            } catch (Throwable $failure) {
                $this->rememberFailure($failure);
                $complete = false;
            }
        }
        $slot->vacate(PHP_INT_MAX, $slot->crashes);

        return $complete;
    }

    private function rememberFailure(Throwable $failure): void
    {
        $this->lastErrorType = Diagnostics::typeOf($failure);
    }

    private function heartbeat(): void
    {
        $now = $this->runtime->monotonic->milliseconds();
        if ($this->lastHeartbeat !== null && $now - $this->lastHeartbeat < self::HEARTBEAT_INTERVAL_MS) {
            return;
        }
        $pid = getmypid();
        $this->directory->writeHeartbeat($this->options->supervisorId, $pid === false ? 0 : $pid, $this->runtime->clock->now(), $this->runId);
        $this->lastHeartbeat = $now;
    }

    private function emit(
        SupervisorEventType $type,
        ?int $slot = null,
        ?string $workerId = null,
        ?int $pid = null,
        ?int $exitCode = null,
        ?int $delayMilliseconds = null,
        ?string $reason = null,
        ?string $errorType = null,
    ): void {
        if ($this->observers === []) {
            return;
        }
        try {
            $event = new SupervisorEvent($type, $this->options->supervisorId, $this->runtime->clock->now(), $slot, $workerId, $pid,
                $exitCode, $delayMilliseconds, $reason, $errorType);
        } catch (Throwable $failure) {
            $this->lastErrorType = Diagnostics::typeOf($failure);
            $this->counters['observer_failures']++;

            return;
        }
        foreach ($this->observers as $observer) {
            try {
                $observer->onSupervisorEvent($event);
            } catch (Throwable) {
                $this->counters['observer_failures']++;
            }
        }
    }
}
