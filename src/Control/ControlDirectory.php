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
 * alike. File names derive only from validated worker IDs; every write uses an exclusively created random
 * temporary file renamed into place;
 * every read is size-, depth- and shape-checked, and anything unexpected is ignored. The directory holds no
 * payloads, tokens or credentials, but anyone who can write to it can stop workers: keep it private to the
 * service account. On POSIX group- and world-writable directories are refused. Windows inherits its directory ACL.
 */
final class ControlDirectory
{
    public const MAX_FILE_BYTES = 65_536;
    private const ALL = '_all';
    private const RENAME_ATTEMPTS = 100;

    private readonly string $path;

    public function __construct(string $path)
    {
        if ($path === '' || str_contains($path, "\0")) {
            throw new ControlDirectoryException('The control directory path is invalid.');
        }
        if (self::isLinkOrJunction($path)) {
            throw new ControlDirectoryException('The control directory must not be a symbolic link or junction.');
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
            if ($permissions !== false && ($permissions & 0o022) !== 0) {
                throw new ControlDirectoryException('The control directory must not be group- or world-writable.');
            }
        }
        $this->path = $real;
    }

    /** Use the directory, creating it (mode 0700 on POSIX) when it is missing. */
    public static function open(string $path): self
    {
        if ($path !== '' && !str_contains($path, "\0") && !is_dir($path)) {
            if (!@mkdir($path, 0o700, true) && !is_dir($path)) {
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
        $this->write(($workerId ?? self::ALL) . '.stop.json', [
            'version' => 1,
            'requested_at_ms' => Time::milliseconds($at),
            'request_id' => bin2hex(random_bytes(16)),
        ]);
    }

    /** The time of the pending stop request for $workerId (or for every worker when null), in Unix milliseconds. */
    public function stopRequestedAt(?string $workerId): ?int
    {
        return $this->stopRequest($workerId)['requested_at_ms'] ?? null;
    }

    /** @return array{requested_at_ms: int, identity: string}|null one atomic request snapshot */
    public function stopRequest(?string $workerId): ?array
    {
        if ($workerId !== null) {
            WorkerId::assertValid($workerId);
        }
        $request = $this->read(($workerId ?? self::ALL) . '.stop.json');
        $at = $request['requested_at_ms'] ?? null;
        if (!is_int($at) || $at < 0) {
            return null;
        }
        $id = $request['request_id'] ?? null;

        return [
            'requested_at_ms' => $at,
            'identity' => is_string($id) && preg_match('/\A[a-f0-9]{32}\z/D', $id) === 1 ? $id : 'legacy:' . $at,
        ];
    }

    /** A request identity, or a timestamp identity for a legacy version-1 request file. */
    public function stopRequestIdentity(?string $workerId): ?string
    {
        return $this->stopRequest($workerId)['identity'] ?? null;
    }

    public function clearStopRequest(?string $workerId): void
    {
        if ($workerId !== null) {
            WorkerId::assertValid($workerId);
        }
        $this->remove(($workerId ?? self::ALL) . '.stop.json');
    }

    public function writeHeartbeat(string $supervisorId, int $pid, DateTimeImmutable $at, ?string $runId = null): void
    {
        WorkerId::assertValid($supervisorId);
        if ($runId !== null && preg_match('/\A[a-f0-9]{32}\z/D', $runId) !== 1) {
            throw new ControlDirectoryException('The supervisor run ID is invalid.');
        }
        $heartbeat = [
            'version' => 1,
            'supervisor_id' => $supervisorId,
            'pid' => $pid,
            'at_ms' => Time::milliseconds($at),
        ];
        if ($runId !== null) {
            $heartbeat['run_id'] = $runId;
        }
        $this->write($supervisorId . '.heartbeat.json', $heartbeat);
    }

    /** The last heartbeat of $supervisorId in Unix milliseconds, or null when there is none. */
    public function heartbeatAt(string $supervisorId): ?int
    {
        WorkerId::assertValid($supervisorId);
        $heartbeat = $this->read($supervisorId . '.heartbeat.json');
        $at = $heartbeat['at_ms'] ?? null;

        return ($heartbeat['supervisor_id'] ?? null) === $supervisorId && is_int($at) && $at >= 0 ? $at : null;
    }

    /** The current supervisor process generation, if the heartbeat uses generation tracking. */
    public function heartbeatRunId(string $supervisorId): ?string
    {
        WorkerId::assertValid($supervisorId);
        $heartbeat = $this->read($supervisorId . '.heartbeat.json');
        $runId = $heartbeat['run_id'] ?? null;

        return ($heartbeat['supervisor_id'] ?? null) === $supervisorId && is_string($runId)
            && preg_match('/\A[a-f0-9]{32}\z/D', $runId) === 1 ? $runId : null;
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
        $this->assertDirectoryIsStillSafe();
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
        $this->assertDirectoryIsStillSafe();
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
        $temporary = null;
        $handle = false;
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $temporary = $this->path . DIRECTORY_SEPARATOR . 'gtw' . bin2hex(random_bytes(16)) . '.tmp';
            $handle = @fopen($temporary, 'x+b');
            if (is_resource($handle)) {
                break;
            }
        }
        if (!is_resource($handle)) {
            throw new ControlDirectoryException('A temporary control file could not be created.');
        }
        try {
            $offset = 0;
            while ($offset < strlen($json)) {
                $written = @fwrite($handle, substr($json, $offset));
                if ($written === false || $written === 0) {
                    throw new ControlDirectoryException('A control file could not be written.');
                }
                $offset += $written;
            }
            if (!@fflush($handle)) {
                throw new ControlDirectoryException('A control file could not be written.');
            }
            @fclose($handle);
            $handle = false;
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
            if (is_resource($handle)) {
                @fclose($handle);
            }
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /** @return array<string, mixed>|null */
    private function read(string $name): ?array
    {
        $this->assertDirectoryIsStillSafe();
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
        $this->assertDirectoryIsStillSafe();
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

    private function assertDirectoryIsStillSafe(): void
    {
        clearstatcache(true, $this->path);
        if (self::isLinkOrJunction($this->path) || realpath($this->path) === false || !is_dir($this->path)) {
            throw new ControlDirectoryException('The control directory was replaced or is no longer a plain directory.');
        }
    }

    private static function isLinkOrJunction(string $path): bool
    {
        if (is_link($path)) {
            return true;
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            return false;
        }

        // PHP 8.5 on Windows reports is_dir() false for a junction, while realpath()
        // resolves it to its target. lstat() reports mode 0 for the reparse point,
        // unlike a regular directory, so check the resolved target's type separately.
        clearstatcache(true, $path);
        $stat = @lstat($path);
        $resolved = @realpath($path);

        return is_array($stat) && is_string($resolved) && is_dir($resolved)
            && (($stat['mode'] & 0xF000) !== 0x4000);
    }
}
