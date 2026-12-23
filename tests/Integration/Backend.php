<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Integration;

use GouveaTech\Queues\Driver\PdoQueueSchema;
use GouveaTech\Workers\Tests\Support\EnvConnectionFactory;
use GouveaTech\Workers\Tests\Support\TempDirectory;
use PDO;
use RuntimeException;

/**
 * One real queue backend, isolated per test by its own table prefix or Redis namespace. Configured by
 * WORKERS_TEST_MYSQL_DSN/_USER/_PASSWORD, WORKERS_TEST_PGSQL_DSN/_USER/_PASSWORD and WORKERS_TEST_REDIS_HOST/_PORT.
 */
final class Backend
{
    /** @param array<string, string> $environment */
    private function __construct(public readonly string $name, public readonly array $environment)
    {
    }

    /** @return list<string> the server backends this run must prove */
    public static function serverNames(): array
    {
        return ['mysql', 'pgsql', 'redis'];
    }

    public static function isConfigured(string $name): bool
    {
        return match ($name) {
            'sqlite' => true,
            'mysql' => self::env('WORKERS_TEST_MYSQL_DSN') !== '',
            'pgsql' => self::env('WORKERS_TEST_PGSQL_DSN') !== '',
            'redis' => self::env('WORKERS_TEST_REDIS_HOST') !== '',
            default => false,
        };
    }

    public static function create(string $name): self
    {
        if (!self::isConfigured($name)) {
            throw new RuntimeException('Backend ' . $name . ' is not configured.');
        }
        $suffix = bin2hex(random_bytes(4));
        $backend = match ($name) {
            'sqlite' => new self('sqlite', [
                'GTW_DRIVER' => 'sqlite',
                'GTW_SQLITE' => TempDirectory::create('gtw-integration') . DIRECTORY_SEPARATOR . 'queue.sqlite',
            ]),
            'mysql', 'pgsql' => new self($name, [
                'GTW_DRIVER' => 'pdo',
                'GTW_PDO_DSN' => self::env('WORKERS_TEST_' . strtoupper($name) . '_DSN'),
                'GTW_PDO_USER' => self::env('WORKERS_TEST_' . strtoupper($name) . '_USER'),
                'GTW_PDO_PASSWORD' => self::env('WORKERS_TEST_' . strtoupper($name) . '_PASSWORD'),
                'GTW_PDO_PREFIX' => 'gtw' . $suffix . '_',
            ]),
            default => new self('redis', [
                'GTW_DRIVER' => 'redis',
                'GTW_REDIS_HOST' => self::env('WORKERS_TEST_REDIS_HOST'),
                'GTW_REDIS_PORT' => self::env('WORKERS_TEST_REDIS_PORT') === '' ? '6379' : self::env('WORKERS_TEST_REDIS_PORT'),
                'GTW_REDIS_NAMESPACE' => 'gtw-' . $suffix,
                'GTW_QUEUES' => 'default,high,low',
            ]),
        };
        $backend->apply();
        if ($backend->environment['GTW_DRIVER'] !== 'redis') {
            PdoQueueSchema::install($backend->pdo(), $backend->environment['GTW_PDO_PREFIX'] ?? 'gtq_');
        }

        return $backend;
    }

    /** @param array<string, string> $settings extra GTW_* settings for connections opened from now on */
    public function with(array $settings): self
    {
        $copy = new self($this->name, $settings + $this->environment);
        $copy->apply();

        return $copy;
    }

    /** Make EnvConnectionFactory in this process use the backend. */
    public function apply(): void
    {
        foreach (['GTW_DRIVER', 'GTW_SQLITE', 'GTW_PDO_DSN', 'GTW_PDO_USER', 'GTW_PDO_PASSWORD', 'GTW_PDO_PREFIX',
            'GTW_REDIS_HOST', 'GTW_REDIS_PORT', 'GTW_REDIS_NAMESPACE', 'GTW_REDIS_MAX_RETRIES', 'GTW_QUEUES'] as $variable) {
            putenv($variable . '=' . ($this->environment[$variable] ?? ''));
        }
    }

    public function factory(): EnvConnectionFactory
    {
        $this->apply();

        return new EnvConnectionFactory();
    }

    /** Cut the connection from the server side, as a restart, failover or idle timeout would. */
    public function cut(object $connection): void
    {
        if ($this->name === 'redis') {
            $id = EnvConnectionFactory::redisCommand($connection, 'CLIENT', 'ID');
            $killed = EnvConnectionFactory::redisCommand(EnvConnectionFactory::redis(), 'CLIENT', 'KILL', 'ID', is_scalar($id) ? (string) $id : '');
            if ($killed !== 1) {
                throw new RuntimeException('Redis did not kill the client.');
            }

            return;
        }
        if (!$connection instanceof PDO) {
            throw new RuntimeException('Expected a PDO connection.');
        }
        $admin = $this->pdo();
        if ($this->name === 'mysql') {
            $id = self::scalar($connection, 'SELECT CONNECTION_ID()');
            $admin->exec('KILL ' . (is_numeric($id) ? (int) $id : 0));

            return;
        }
        if ($this->name === 'pgsql') {
            $id = self::scalar($connection, 'SELECT pg_backend_pid()');
            $statement = $admin->prepare('SELECT pg_terminate_backend(?)');
            $statement->execute([is_numeric($id) ? (int) $id : 0]);
            if (!in_array($statement->fetchColumn(), [true, 1, '1', 't'], true)) {
                throw new RuntimeException('PostgreSQL did not terminate the backend.');
            }

            return;
        }
        throw new RuntimeException('SQLite connections cannot be cut from outside.');
    }

    public function drop(): void
    {
        if ($this->name === 'redis') {
            $redis = EnvConnectionFactory::redis();
            $keys = EnvConnectionFactory::redisCommand($redis, 'KEYS', '*' . ($this->environment['GTW_REDIS_NAMESPACE'] ?? 'missing') . '*');
            foreach (is_array($keys) ? $keys : [] as $key) {
                if (is_string($key)) {
                    EnvConnectionFactory::redisCommand($redis, 'DEL', $key);
                }
            }

            return;
        }
        if ($this->name !== 'sqlite') {
            $this->pdo()->exec('DROP TABLE IF EXISTS ' . PdoQueueSchema::tableName($this->environment['GTW_PDO_PREFIX'] ?? 'gtq_'));
        }
    }

    private function pdo(): PDO
    {
        if ($this->name === 'sqlite') {
            return new PDO('sqlite:' . ($this->environment['GTW_SQLITE'] ?? ''), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        }
        $user = $this->environment['GTW_PDO_USER'] ?? '';
        $password = $this->environment['GTW_PDO_PASSWORD'] ?? '';

        return new PDO($this->environment['GTW_PDO_DSN'] ?? '', $user === '' ? null : $user, $password === '' ? null : $password,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }

    private static function scalar(PDO $connection, string $sql): mixed
    {
        $statement = $connection->prepare($sql);
        $statement->execute();

        return $statement->fetchColumn();
    }

    private static function env(string $name): string
    {
        $value = getenv($name);

        return is_string($value) ? $value : '';
    }
}
