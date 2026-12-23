<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Console;

use GouveaTech\Console\CommandDefinition;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OptionDefinition;
use GouveaTech\Console\OutputChannel;
use GouveaTech\Console\OutputFormatter;
use GouveaTech\Console\OutputInterface;
use GouveaTech\Console\ValueType;
use GouveaTech\Queues\Clock\SystemClock;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Exception\ControlDirectoryException;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Internal\Time;
use GouveaTech\Workers\WorkerExitCode;

/** workers:status: the state each local worker last published to the control directory. */
final class StatusCommand implements CommandInterface
{
    public function __construct(private readonly WorkerConsoleSettings $settings)
    {
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('workers:status', 'Show the state published by local workers.', [], [
            new OptionDefinition('control-dir', ValueType::STRING, description: 'Control directory.'),
            new OptionDefinition('prune', ValueType::INTEGER, description: 'First remove stopped workers not updated for this many seconds.'),
        ]);
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $path = $input->option('control-dir');
            $path = is_string($path) ? $path : $this->settings->controlDirectory;
            if ($path === null) {
                throw new InvalidWorkerConfigurationException('workers:status needs a control directory.');
            }
            $directory = new ControlDirectory($path);
            $now = (new SystemClock())->now();
            $prune = $input->option('prune');
            if ($prune !== null) {
                if (!is_int($prune) || $prune < 0 || $prune > 31_536_000) {
                    throw new InvalidWorkerConfigurationException('--prune must be between 0 and 31536000 seconds.');
                }
                $removed = $directory->pruneStopped($now->modify('-' . $prune . ' seconds'));
                $output->writeLine('Removed ' . $removed . ' stopped worker state(s).');
            }
            $states = $directory->states();
        } catch (InvalidWorkerConfigurationException|ControlDirectoryException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return WorkerExitCode::USAGE->value;
        }
        if ($states === []) {
            $output->writeLine('No worker state found.');

            return WorkerExitCode::STOPPED->value;
        }
        $nowMs = Time::milliseconds($now);
        $rows = [];
        foreach ($states as $state) {
            $updated = is_int($state['updated_at_ms'] ?? null) ? $state['updated_at_ms'] : null;
            $rows[] = [
                self::text($state['worker_id'] ?? null),
                self::text($state['state'] ?? null),
                self::text($state['pid'] ?? null),
                self::text($state['jobs_processed'] ?? null),
                self::text($state['jobs_completed'] ?? null),
                self::text($state['consecutive_failures'] ?? null),
                is_int($state['memory_bytes'] ?? null) ? (string) intdiv($state['memory_bytes'], 1_048_576) : '-',
                $updated === null ? '-' : (string) max(0, intdiv($nowMs - $updated, 1000)),
                self::text($state['stop_reason'] ?? null),
            ];
        }
        $output->writeLine(OutputFormatter::table(
            ['worker', 'state', 'pid', 'processed', 'completed', 'failing', 'memory MiB', 'updated s ago', 'stop reason'],
            $rows,
        ));

        return WorkerExitCode::STOPPED->value;
    }

    private static function text(mixed $value): string
    {
        return is_int($value) || (is_string($value) && preg_match('/\A[A-Za-z0-9_.:-]{1,64}\z/D', $value) === 1) ? (string) $value : '-';
    }
}
