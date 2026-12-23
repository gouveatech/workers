<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Support;

use GouveaTech\Queues\Contract\QueueDriverInterface;
use GouveaTech\Queues\Driver\PdoQueueDriver;
use GouveaTech\Queues\Driver\RedisQueueDriver;
use GouveaTech\Workers\Contract\ConnectionFactoryInterface;
use PDO;
use RuntimeException;

/**
 * Opens a new connection per connect() from GTW_* environment variables: GTW_DRIVER is sqlite (GTW_SQLITE),
 * pdo (GTW_PDO_DSN, GTW_PDO_USER, GTW_PDO_PASSWORD, GTW_PDO_PREFIX) or redis (GTW_REDIS_HOST, GTW_REDIS_PORT,
 * GTW_REDIS_PASSWORD, GTW_REDIS_NAMESPACE, GTW_QUEUES). The last connection is kept for tests that cut it.
 */
final class EnvConnectionFactory implements ConnectionFactoryInterface
{
    public ?object $lastConnection = null;
    public int $connects = 0;

    public function connect(): QueueDriverInterface
    {
        $this->connects++;
        $driver = self::env('GTW_DRIVER', 'sqlite');
        if ($driver === 'redis') {
            $redis = self::redis();
            $this->lastConnection = $redis;
            $queues = array_values(array_filter(explode(',', self::env('GTW_QUEUES', 'default'))));

            return new RedisQueueDriver($redis, self::env('GTW_REDIS_NAMESPACE', 'gtw'), $queues === [] ? ['default'] : $queues);
        }
        if ($driver === 'pdo') {
            $user = self::env('GTW_PDO_USER', '');
            $password = self::env('GTW_PDO_PASSWORD', '');
            $pdo = new PDO(self::env('GTW_PDO_DSN', ''), $user === '' ? null : $user, $password === '' ? null : $password,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
            $this->lastConnection = $pdo;

            return new PdoQueueDriver($pdo, self::env('GTW_PDO_PREFIX', 'gtq_'));
        }
        $pdo = new PDO('sqlite:' . self::env('GTW_SQLITE', ''), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        $this->lastConnection = $pdo;

        return new PdoQueueDriver($pdo);
    }

    public static function redis(): object
    {
        if (!extension_loaded('redis')) {
            throw new RuntimeException('ext-redis is required for the Redis driver.');
        }
        $redis = new \Redis();
        if ($redis->connect(self::env('GTW_REDIS_HOST', '127.0.0.1'), (int) self::env('GTW_REDIS_PORT', '6379'), 3.0) !== true) {
            throw new RuntimeException('Could not connect to Redis.');
        }
        // phpredis reconnects on its own when it finds the socket closed before sending a command (OPT_MAX_RETRIES).
        // GTW_REDIS_MAX_RETRIES=0 turns that off, so a server-side disconnect reaches the driver as a failure.
        $retries = self::env('GTW_REDIS_MAX_RETRIES', '');
        if ($retries !== '' && defined('Redis::OPT_MAX_RETRIES')) {
            $redis->setOption((int) constant('Redis::OPT_MAX_RETRIES'), (int) $retries);
        }
        $password = self::env('GTW_REDIS_PASSWORD', '');
        if ($password !== '') {
            self::redisCommand($redis, 'AUTH', $password);
        }

        return $redis;
    }

    public static function redisCommand(object $redis, string ...$arguments): mixed
    {
        $command = [$redis, 'rawCommand'];
        if (!is_callable($command)) {
            throw new RuntimeException('The Redis client has no rawCommand().');
        }

        return $command(...$arguments);
    }

    public static function env(string $name, string $default): string
    {
        $value = getenv($name);

        return is_string($value) && $value !== '' ? $value : $default;
    }
}
