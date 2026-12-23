<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Console;

use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Supervisor\ProcessOutput;

/**
 * Application settings of the worker commands. $entryCommand starts this same console application, for
 * example [PHP_BINARY, '/srv/app/bin/console']; workers:supervise appends "workers:run" and the validated
 * worker options to it. It is configured by the application, never read from the command line.
 */
final class WorkerConsoleSettings
{
    /** @var non-empty-list<string> */
    public readonly array $entryCommand;

    /** @var non-empty-list<string> */
    public readonly array $defaultQueues;

    /**
     * @param array<array-key, mixed> $entryCommand
     * @param array<array-key, mixed> $defaultQueues
     */
    public function __construct(
        array $entryCommand,
        public readonly ?string $controlDirectory = null,
        array $defaultQueues = ['default'],
        public readonly ?string $workingDirectory = null,
        public readonly ProcessOutput $childOutput = ProcessOutput::INHERIT,
    ) {
        $command = [];
        foreach ($entryCommand as $argument) {
            if (!is_string($argument) || $argument === '' || str_contains($argument, "\0")) {
                throw new InvalidWorkerConfigurationException('The entry command needs non-empty arguments without NUL bytes.');
            }
            $command[] = $argument;
        }
        if ($command === []) {
            throw new InvalidWorkerConfigurationException('The entry command must not be empty.');
        }
        $this->entryCommand = $command;
        $queues = [];
        foreach ($defaultQueues as $queue) {
            if (!is_string($queue)) {
                throw new InvalidWorkerConfigurationException('Default queues must be strings.');
            }
            $queues[] = $queue;
        }
        if ($queues === []) {
            throw new InvalidWorkerConfigurationException('Configure at least one default queue.');
        }
        $this->defaultQueues = $queues;
    }
}
