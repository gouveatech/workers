<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Control;

use DateTimeImmutable;
use GouveaTech\Workers\Exception\ControlDirectoryException;
use GouveaTech\Workers\Internal\Time;
use GouveaTech\Workers\WorkerId;
use JsonException;

/**
 * A local directory through which workers publish their state and receive stop requests, on Linux and Windows
 * alike. File names derive only from validated worker IDs; every write is a temporary file renamed into place;
 * every read is size-, depth- and shape-checked, and anything unexpected is ignored. The directory holds no
 * payloads, tokens or credentials, but anyone who can write to it can stop workers: keep it private to the
 * service account. On POSIX a world-writable directory is refused.
 */
final class ControlDirectory
{
    public const MAX_FILE_BYTES = 65_536;
    private const ALL = '_all';
    private const RENAME_ATTEMPTS = 20;

    private readonly string $path;

    public function __construct(string $path)
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new ControlDirectoryException('The control directory path is invalid.');
        }
        $real = realpath($path);
        if ($real === false || !is_dir($real)) {
            throw new ControlDirectoryException('The control directory does not exist.');
        }
        if (!is_writable($real)) {
            throw new ControlDirectoryException('The control directory is not writable by this process.');
        }
        if (DIRECTORY_SEPARATOR === '/') {
            $permissions = @fileperms($real);
            if ($permissions !== false && ($permissions & 0o002) !== 0) {
                throw new ControlDirectoryException('The control directory must not be world-writable.');
            }
        }
        $this->path = $real;
    }

    /** Use the directory, creating it (mode 0770 on POSIX) when it is missing. */
    public static function open(string $path): self
    {
        if ($path !== '' && !str_contains($path, "\0") && !is_dir($path)) {
            if (!@mkdir($path, 0o770, true) && !is_dir($path)) {
                throw new ControlDirectoryException('The control directory could not be created.');
            }
        }

        return new self($path);
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @param array<string, int|string|null|list<string>> $state */
    public function writeState(string $workerId, array $state): void
    {
        WorkerId::assertValid($workerId);
        $this->write($workerId . '.state.json', ['version' => 1, 'worker_id' => $workerId] + $state);
    }

    /** @return array<string, mixed>|null */
    public function readState(string $workerId): ?array
    {
        WorkerId::assertValid($workerId);
        $state = $this->read($workerId . '.state.json');

        return $state !== null && ($state['worker_id'] ?? null) === $workerId ? $state : null;
    }

    /** @return list<array<string, mixed>> every readable worker state, sorted by worker ID */
    public function states(): array
    {
        $states = [];
        foreach ($this->workerIdsWith('.state.json') as $workerId) {
            $state = $this->readState($workerId);
            if ($state !== null) {
                $states[] = $state;
            }
        }

        return $states;
    }

    public function removeState(string $workerId): void
    {
        WorkerId::assertValid($workerId);
        $this->remove($workerId . '.state.json');
    }

    /** Ask one worker, or every worker using this directory when $workerId is null, to stop after its current job. */
    public function requestStop(?string $workerId, DateTimeImmutable $at): void
    {
        if ($workerId !== null) {
            WorkerId::assertValid($workerId);
        }
        $this->write(($workerId ?? self::ALL) . '.stop.json', ['version' => 1, 'requested_at_ms' => Time::milliseconds($at)]);
    }

    /** The time of the pending stop request for $workerId (or for every worker when null), in Unix milliseconds. */
    public function stopRequestedAt(?string $workerId): ?int
    {
        if ($workerId !== null) {
            WorkerId::assertValid($workerId);
        }
        $request = $this->read(($workerId ?? self::ALL) . '.stop.json');
        $at = $request['requested_at_ms'] ?? null;

        return is_int($at) && $at >= 0 ? $at : null;
    }

    public function clearStopRequest(?string $workerId): void
    {
        if ($workerId !== null) {
            WorkerId::assertValid($workerId);
        }
        $this->remove(($workerId ?? self::ALL) . '.stop.json');
    }

    public function writeHeartbeat(string $supervisorId, int $pid, DateTimeImmutable $at): void
    {
        WorkerId::assertValid($supervisorId);
        $this->write($supervisorId . '.heartbeat.json', [
            'version' => 1,
            'supervisor_id' => $supervisorId,
            'pid' => $pid,
            'at_ms' => Time::milliseconds($at),
        ]);
    }

    /** The last heartbeat of $supervisorId in Unix milliseconds, or null when there is none. */
    public function heartbeatAt(string $supervisorId): ?int
    {
        WorkerId::assertValid($supervisorId);
        $heartbeat = $this->read($supervisorId . '.heartbeat.json');
        $at = $heartbeat['at_ms'] ?? null;

        return ($heartbeat['supervisor_id'] ?? null) === $supervisorId && is_int($at) && $at >= 0 ? $at : null;
    }

    public function removeHeartbeat(string $supervisorId): void
    {
        WorkerId::assertValid($supervisorId);
        $this->remove($supervisorId . '.heartbeat.json');
    }

    /** Remove the states of stopped workers last updated before $before; return how many were removed. */
    public function pruneStopped(DateTimeImmutable $before): int
    {
        $limit = Time::milliseconds($before);
        $removed = 0;
        foreach ($this->states() as $state) {
            $updated = $state['updated_at_ms'] ?? null;
            $workerId = $state['worker_id'] ?? null;
            if (($state['state'] ?? null) === 'stopped' && is_int($updated) && $updated < $limit && is_string($workerId)) {
                $this->removeState($workerId);
                $removed++;
            }
        }

        return $removed;
    }

    /** @return list<string> */
    private function workerIdsWith(string $suffix): array
    {
        $names = @scandir($this->path);
        if ($names === false) {
            throw new ControlDirectoryException('The control directory cannot be listed.');
        }
        $ids = [];
        foreach ($names as $name) {
            if (str_ends_with($name, $suffix)) {
                $workerId = substr($name, 0, -strlen($suffix));
                if (WorkerId::isValid($workerId)) {
                    $ids[] = $workerId;
                }
            }
        }
        sort($ids);

        return $ids;
    }

    /** @param array<string, mixed> $data */
    private function write(string $name, array $data): void
    {
        try {
            $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        } catch (JsonException) {
            throw new ControlDirectoryException('Control data could not be encoded.');
        }
        if (strlen($json) > self::MAX_FILE_BYTES) {
            throw new ControlDirectoryException('Control data is too large.');
        }
        $target = $this->path . DIRECTORY_SEPARATOR . $name;
        if (is_link($target)) {
            throw new ControlDirectoryException('Control files must not be symbolic links.');
        }
        $temporary = @tempnam($this->path, 'gtw');
        if ($temporary === false) {
            throw new ControlDirectoryException('A temporary control file could not be created.');
        }
        try {
            if (@file_put_contents($temporary, $json, LOCK_EX) !== strlen($json)) {
                throw new ControlDirectoryException('A control file could not be written.');
            }
            for ($attempt = 1; ; $attempt++) {
                // Windows refuses to replace a file that another process holds open; such a reader finishes quickly.
                if (@rename($temporary, $target)) {
                    return;
                }
                if ($attempt >= self::RENAME_ATTEMPTS) {
                    throw new ControlDirectoryException('A control file could not be replaced.');
                }
                usleep(5_000);
            }
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function read(string $name): ?array
    {
        $file = $this->path . DIRECTORY_SEPARATOR . $name;
        if (!is_file($file) || is_link($file)) {
            return null;
        }
        $size = @filesize($file);
        if ($size === false || $size > self::MAX_FILE_BYTES) {
            return null;
        }
        $json = @file_get_contents($file, false, null, 0, self::MAX_FILE_BYTES);
        if (!is_string($json) || $json === '') {
            return null;
        }
        try {
            $data = json_decode($json, true, 4, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException) {
            return null;
        }
        if (!is_array($data) || ($data['version'] ?? null) !== 1) {
            return null;
        }
        $validated = [];
        foreach ($data as $key => $value) {
            if (!is_string($key)) {
                return null;
            }
            $validated[$key] = $value;
        }

        return $validated;
    }

    private function remove(string $name): void
    {
        $file = $this->path . DIRECTORY_SEPARATOR . $name;
        if (is_file($file) || is_link($file)) {
            for ($attempt = 1; $attempt <= self::RENAME_ATTEMPTS; $attempt++) {
                if (@unlink($file) || !file_exists($file)) {
                    return;
                }
                usleep(5_000);
            }
        }
    }
}
