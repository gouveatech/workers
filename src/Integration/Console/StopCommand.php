<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Console;

use GouveaTech\Console\CommandDefinition;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OptionDefinition;
use GouveaTech\Console\OutputChannel;
use GouveaTech\Console\OutputInterface;
use GouveaTech\Console\ValueType;
use GouveaTech\Queues\Clock\SystemClock;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Exception\ControlDirectoryException;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\WorkerExitCode;
use GouveaTech\Workers\WorkerId;

/** workers:stop: ask one worker or supervisor, or all of them, to stop after the current job. */
final class StopCommand implements CommandInterface
{
    public function __construct(private readonly WorkerConsoleSettings $settings)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('workers:stop', 'Ask workers to stop gracefully after their current job.', [], [
            new OptionDefinition('worker-id', ValueType::STRING, description: 'Stop only this worker or supervisor; all of them when omitted.'),
            new OptionDefinition('control-dir', ValueType::STRING, description: 'Control directory.'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $path = $input->option('control-dir');
            $path = is_string($path) ? $path : $this->settings->controlDirectory;
            if ($path === null) {
                throw new InvalidWorkerConfigurationException('workers:stop needs a control directory.');
            }
            $workerId = $input->option('worker-id');
            if ($workerId !== null && !is_string($workerId)) {
                throw new InvalidWorkerConfigurationException('The worker ID is invalid.');
            }
            if ($workerId !== null) {
                WorkerId::assertValid($workerId);
            }
            $directory = new ControlDirectory($path);
            $directory->requestStop($workerId, (new SystemClock())->now());
        } catch (InvalidWorkerConfigurationException|ControlDirectoryException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return WorkerExitCode::USAGE->value;
        }
        $output->writeLine($workerId === null
            ? 'Stop requested for every worker and supervisor using this control directory.'
            : 'Stop requested for ' . $workerId . '.');

        return WorkerExitCode::STOPPED->value;
    }
}
