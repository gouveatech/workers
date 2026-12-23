<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Exception\ControlDirectoryException;
use GouveaTech\Workers\Exception\SupervisorAlreadyRunningException;
use GouveaTech\Workers\WorkerId;

/** Holds an OS-backed, per-ID lock for the complete lifetime of one supervisor run. */
final class SupervisorLock
{
    /** @param resource $handle */
    private function __construct(private $handle)
    {
    }

    public static function acquire(ControlDirectory $directory, string $supervisorId): self
    {
        WorkerId::assertValid($supervisorId);
        $path = $directory->path() . DIRECTORY_SEPARATOR . $supervisorId . '.supervisor.lock';
        if (is_link($path)) {
            throw new ControlDirectoryException('The supervisor lock must not be a symbolic link.');
        }
        // Child workers are started with proc_open(). Keep this descriptor close-on-exec so they cannot
        // inherit the supervisor's flock and keep it alive after the supervisor itself dies.
        $handle = @fopen($path, 'c+be');
        if (!is_resource($handle)) {
            throw new ControlDirectoryException('The supervisor lock file could not be opened.');
        }
        if (!@flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new SupervisorAlreadyRunningException('A supervisor with this ID is already running.');
        }

        return new self($handle);
    }

    public function release(): void
    {
        if (!is_resource($this->handle)) {
            return;
        }
        @flock($this->handle, LOCK_UN);
        fclose($this->handle);
    }

    public function __destruct()
    {
        $this->release();
    }
}
