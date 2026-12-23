<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Console;

use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OptionDefinition;
use GouveaTech\Console\ValueType;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\QueueOrder;
use GouveaTech\Workers\WorkerOptions;

/** @internal Shared worker options of workers:run, workers:once, workers:drain and workers:supervise. */
final class WorkerOptionDefinitions
{
    private function __construct()
    {
    }

    /** @return list<OptionDefinition> */
    public static function worker(): array
    {
        return [
            new OptionDefinition('queue', ValueType::STRING, 'q', repeatable: true, description: 'Queue to consume; repeat for several, first has priority.'),
            new OptionDefinition('order', ValueType::STRING, default: 'priority', description: 'Queue order: priority, round-robin or weighted.'),
            new OptionDefinition('weight', ValueType::STRING, repeatable: true, description: 'Weight of a queue as name=weight (1-1000), with --order=weighted.'),
            new OptionDefinition('lease', ValueType::INTEGER, default: 60, description: 'Lease duration in seconds.'),
            new OptionDefinition('max-jobs', ValueType::INTEGER, default: 0, description: 'Stop after this many jobs (0: no limit).'),
            new OptionDefinition('max-time', ValueType::INTEGER, default: 0, description: 'Stop after this many seconds (0: no limit).'),
            new OptionDefinition('max-memory', ValueType::INTEGER, default: 0, description: 'Stop when memory reaches this many MiB (0: no limit).'),
            new OptionDefinition('max-failures', ValueType::INTEGER, default: 0, description: 'Stop after this many consecutive failures (0: no limit).'),
            new OptionDefinition('max-idle', ValueType::INTEGER, default: 0, description: 'Stop after this many idle seconds (0: no limit).'),
            new OptionDefinition('idle-min', ValueType::INTEGER, default: 100, description: 'First idle wait in milliseconds.'),
            new OptionDefinition('idle-max', ValueType::INTEGER, default: 5000, description: 'Longest idle wait in milliseconds.'),
            new OptionDefinition('reconnect-attempts', ValueType::INTEGER, default: 5, description: 'Connection attempts before giving up.'),
        ];
    }

    /** @param non-empty-list<string> $defaultQueues */
    public static function parse(InputInterface $input, array $defaultQueues): WorkerOptions
    {
        $queues = self::strings($input->option('queue'));
        $order = QueueOrder::tryFrom(self::string($input->option('order'), 'priority'));
        if ($order === null) {
            throw new InvalidWorkerConfigurationException('The queue order must be priority, round-robin or weighted.');
        }
        $weights = [];
        foreach (self::strings($input->option('weight')) as $weight) {
            if (preg_match('/\A([A-Za-z0-9][A-Za-z0-9._-]{0,62})=([0-9]{1,4})\z/D', $weight, $match) !== 1) {
                throw new InvalidWorkerConfigurationException('Weights use the form queue=weight.');
            }
            if (isset($weights[$match[1]])) {
                throw new InvalidWorkerConfigurationException('Each queue may have only one weight.');
            }
            $weights[$match[1]] = (int) $match[2];
        }
        $memory = self::integer($input->option('max-memory'));
        if ($memory < 0 || $memory > 1_048_576) {
            throw new InvalidWorkerConfigurationException('Maximum memory must be between 0 and 1048576 MiB.');
        }

        return new WorkerOptions(
            queues: $queues === [] ? $defaultQueues : $queues,
            order: $order,
            weights: $weights,
            leaseSeconds: self::integer($input->option('lease')),
            maxJobs: self::integer($input->option('max-jobs')),
            maxRuntimeSeconds: self::integer($input->option('max-time')),
            maxMemoryBytes: $memory * 1_048_576,
            maxConsecutiveFailures: self::integer($input->option('max-failures')),
            maxIdleSeconds: self::integer($input->option('max-idle')),
            idleMinMilliseconds: self::integer($input->option('idle-min')),
            idleMaxMilliseconds: self::integer($input->option('idle-max')),
            reconnectAttempts: self::integer($input->option('reconnect-attempts')),
        );
    }

    /**
     * The same options as command-line arguments for a supervised child.
     *
     * @return list<string>
     */
    public static function arguments(WorkerOptions $options): array
    {
        $arguments = [];
        foreach ($options->queues as $queue) {
            $arguments[] = '--queue=' . $queue;
        }
        $arguments[] = '--order=' . $options->order->value;
        foreach ($options->weights as $queue => $weight) {
            $arguments[] = '--weight=' . $queue . '=' . $weight;
        }
        $arguments[] = '--lease=' . $options->leaseSeconds;
        $arguments[] = '--max-jobs=' . $options->maxJobs;
        $arguments[] = '--max-time=' . $options->maxRuntimeSeconds;
        $arguments[] = '--max-memory=' . intdiv($options->maxMemoryBytes, 1_048_576);
        $arguments[] = '--max-failures=' . $options->maxConsecutiveFailures;
        $arguments[] = '--max-idle=' . $options->maxIdleSeconds;
        $arguments[] = '--idle-min=' . $options->idleMinMilliseconds;
        $arguments[] = '--idle-max=' . $options->idleMaxMilliseconds;
        $arguments[] = '--reconnect-attempts=' . $options->reconnectAttempts;

        return $arguments;
    }

    /** @return list<string> */
    public static function strings(mixed $value): array
    {
        if ($value === null) {
            return [];
        }
        if (!is_array($value)) {
            throw new InvalidWorkerConfigurationException('A repeatable option has an invalid value.');
        }
        $strings = [];
        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new InvalidWorkerConfigurationException('A repeatable option has an invalid value.');
            }
            $strings[] = $item;
        }

        return $strings;
    }

    public static function string(mixed $value, string $default): string
    {
        if ($value === null) {
            return $default;
        }
        if (!is_string($value)) {
            throw new InvalidWorkerConfigurationException('An option has an invalid value.');
        }

        return $value;
    }

    public static function integer(mixed $value, int $default = 0): int
    {
        if ($value === null) {
            return $default;
        }
        if (!is_int($value)) {
            throw new InvalidWorkerConfigurationException('An option has an invalid value.');
        }

        return $value;
    }
}
