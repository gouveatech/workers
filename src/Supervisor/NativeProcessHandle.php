<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

use GouveaTech\Workers\Contract\ProcessHandleInterface;

/** A child started with proc_open(). The exit code is cached: PHP reports it only once. */
final class NativeProcessHandle implements ProcessHandleInterface
{
    private ?int $exitCode = null;
    private bool $closed = false;

    /** @param resource $process */
    public function __construct(private $process, private readonly int $pid)
    {
    }

    public function pid(): int
    {
        return $this->pid;
    }

    public function isRunning(): bool
    {
        if ($this->exitCode !== null || $this->closed) {
            return false;
        }
        $status = proc_get_status($this->process);
        if ($status['running']) {
            return true;
        }
        $code = $status['exitcode'];
        if ($status['signaled'] && $status['termsig'] > 0) {
            $code = 128 + $status['termsig'];
        }
        $this->exitCode = $code >= 0 ? $code : 255;
        $this->close();

        return false;
    }

    public function exitCode(): ?int
    {
        $this->isRunning();

        return $this->exitCode;
    }

    public function signalStop(): bool
    {
        if (DIRECTORY_SEPARATOR === '\\' || !$this->isRunning()) {
            return false;
        }

        return proc_terminate($this->process, 15);
    }

    public function kill(): void
    {
        if ($this->isRunning()) {
            proc_terminate($this->process, 9);
        }
    }

    private function close(): void
    {
        if (!$this->closed) {
            $this->closed = true;
            proc_close($this->process);
        }
    }
}
