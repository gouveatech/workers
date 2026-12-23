<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Supervisor;

use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;

/**
 * A process to start: an argument vector, never a shell string. proc_open() receives the list as is, so no
 * shell parses it and no argument can inject a command. Arguments may not contain NUL bytes.
 */
final class ProcessSpecification
{
    public const MAX_ARGUMENTS = 256;
    public const MAX_ARGUMENT_BYTES = 4_096;

    /** @var non-empty-list<string> */
    public readonly array $command;

    /** @var array<string, string> */
    public readonly array $environment;

    /**
     * @param array<array-key, mixed> $command executable first, then its arguments
     * @param array<array-key, mixed> $environment variables added to (or replacing) the inherited environment
     */
    public function __construct(
        array $command,
        public readonly ?string $workingDirectory = null,
        array $environment = [],
        public readonly ProcessOutput $output = ProcessOutput::INHERIT,
        public readonly bool $inheritEnvironment = true,
    ) {
        if ($command === [] || !array_is_list($command) || count($command) > self::MAX_ARGUMENTS) {
            throw new InvalidWorkerConfigurationException('A process command needs 1 to 256 arguments.');
        }
        $validated = [];
        foreach ($command as $argument) {
            if (!is_string($argument) || str_contains($argument, "\0") || strlen($argument) > self::MAX_ARGUMENT_BYTES) {
                throw new InvalidWorkerConfigurationException('Process arguments must be strings without NUL bytes, up to 4096 bytes.');
            }
            $validated[] = $argument;
        }
        if ($validated[0] === '') {
            throw new InvalidWorkerConfigurationException('The process executable must not be empty.');
        }
        $this->command = $validated;
        if ($workingDirectory !== null && (str_contains($workingDirectory, "\0") || !is_dir($workingDirectory))) {
            throw new InvalidWorkerConfigurationException('The working directory does not exist.');
        }
        $variables = [];
        foreach ($environment as $name => $value) {
            if (!is_string($name) || preg_match('/\A[A-Za-z_][A-Za-z0-9_]{0,127}\z/D', $name) !== 1
                || !is_string($value) || str_contains($value, "\0") || strlen($value) > 32_768) {
                throw new InvalidWorkerConfigurationException('Environment variables need safe names and values without NUL bytes.');
            }
            $variables[$name] = $value;
        }
        $this->environment = $variables;
    }

    /** @param list<string> $arguments */
    public function withArguments(array $arguments): self
    {
        return new self(array_merge($this->command, $arguments), $this->workingDirectory, $this->environment, $this->output,
            $this->inheritEnvironment);
    }
}
