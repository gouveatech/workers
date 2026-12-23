<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

interface ProcessHandleInterface
{
    public function pid(): int;

    public function isRunning(): bool;

    /** The exit code once the process ended, otherwise null. */
    public function exitCode(): ?int;

    /** Ask the process to stop gracefully (SIGTERM on POSIX). Windows has no native equivalent. */
    public function signalStop(): bool;

    /** End the process at once (SIGKILL on POSIX, TerminateProcess on Windows). */
    public function kill(): void;
}
