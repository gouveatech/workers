<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Console;

use Closure;
use GouveaTech\Console\CommandDefinition;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\InputInterface;
use GouveaTech\Console\OptionDefinition;
use GouveaTech\Console\OutputChannel;
use GouveaTech\Console\OutputInterface;
use GouveaTech\Console\ValueType;
use GouveaTech\Queues\Clock\SystemClock;
use GouveaTech\Workers\Contract\SignalHandlerInterface;
use GouveaTech\Workers\Contract\WorkerObserverInterface;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Control\ControlDirectoryObserver;
use GouveaTech\Workers\Control\ControlDirectoryStopSource;
use GouveaTech\Workers\Control\SupervisorHeartbeatStopSource;
use GouveaTech\Workers\Exception\ControlDirectoryException;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Exception\WorkerException;
use GouveaTech\Workers\Internal\Time;
use GouveaTech\Workers\Signal\NativeSignalHandler;
use GouveaTech\Workers\Signal\NullSignalHandler;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\WorkerExitCode;
use GouveaTech\Workers\WorkerFactory;
use GouveaTech\Workers\WorkerId;
use GouveaTech\Workers\WorkerMode;

/** workers:run, workers:once and workers:drain. */
final class RunWorkerCommand implements CommandInterface
{
    /** @var Closure(): SignalHandlerInterface */
    private readonly Closure $signals;

    /** @param (Closure(): SignalHandlerInterface)|null $signals */
    public function __construct(
        private readonly WorkerMode $mode,
        private readonly WorkerFactory $workers,
        private readonly WorkerConsoleSettings $settings,
        ?Closure $signals = null,
    ) {
        $this->signals = $signals ?? static fn (): SignalHandlerInterface => NativeSignalHandler::forPlatform();
    }

    public static function definition(WorkerMode $mode): CommandDefinition
    {
        [$name, $description] = match ($mode) {
            WorkerMode::CONTINUOUS => ['workers:run', 'Consume queues until stopped or a limit is reached.'],
            WorkerMode::ONCE => ['workers:once', 'Process at most one job, then exit.'],
            WorkerMode::DRAIN => ['workers:drain', 'Process jobs until every queue is empty, then exit.'],
        };

        return new CommandDefinition($name, $description, [], array_merge(WorkerOptionDefinitions::worker(), [
            new OptionDefinition('worker-id', ValueType::STRING, description: 'Worker ID (lowercase letters, digits, hyphens); random by default.'),
            new OptionDefinition('control-dir', ValueType::STRING, description: 'Control directory for state and stop requests.'),
            new OptionDefinition('supervisor-id', ValueType::STRING, description: 'Set by workers:supervise: stop when this supervisor disappears.'),
            new OptionDefinition('supervisor-timeout', ValueType::INTEGER, default: 30, description: 'Seconds without a supervisor heartbeat before stopping.'),
            new OptionDefinition('supervisor-run-id', ValueType::STRING, description: 'Set by workers:supervise to identify the supervisor process generation.'),
            new OptionDefinition('not-before', ValueType::INTEGER, description: 'Set by workers:supervise: ignore stop requests older than this Unix time in milliseconds.'),
        ]));
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $options = WorkerOptionDefinitions::parse($input, $this->settings->defaultQueues);
            $workerIdOption = $input->option('worker-id');
            $workerId = is_string($workerIdOption) ? $workerIdOption : WorkerId::generate();
            WorkerId::assertValid($workerId);
            $token = new StopToken();
            $observers = $this->control($input, $workerId, $options->queues, $token);
        } catch (InvalidWorkerConfigurationException|ControlDirectoryException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return WorkerExitCode::USAGE->value;
        }
        $worker = $this->workers->create($options, $workerId, $observers);
        $signals = ($this->signals)();
        try {
            $signals->install($token);
        } catch (WorkerException) {
            $signals = new NullSignalHandler();
        }
        try {
            $result = $worker->execute($this->mode, $token);
        } finally {
            $signals->uninstall();
        }
        $stats = $result->stats;
        $output->writeLine(sprintf(
            'Worker %s stopped: %s (exit %d). Jobs: %d processed, %d completed, %d failed; %d reconnects.',
            $worker->id(),
            $result->reason->value,
            $result->exitCode()->value,
            $stats->jobsProcessed,
            $stats->jobsCompleted,
            $stats->jobsFailed(),
            $stats->reconnects,
        ));
        if ($stats->lastErrorType !== null && $result->exitCode() !== WorkerExitCode::STOPPED) {
            $output->writeLine('Last error type: ' . $stats->lastErrorType, OutputChannel::STDERR);
        }

        return $result->exitCode()->value;
    }

    /**
     * @param non-empty-list<string> $queues
     * @return list<WorkerObserverInterface>
     */
    private function control(InputInterface $input, string $workerId, array $queues, StopToken $token): array
    {
        $path = $input->option('control-dir');
        $path = is_string($path) ? $path : $this->settings->controlDirectory;
        $supervisorId = $input->option('supervisor-id');
        if ($path === null) {
            if ($supervisorId !== null) {
                throw new InvalidWorkerConfigurationException('A supervised worker needs a control directory.');
            }

            return [];
        }
        $directory = ControlDirectory::open($path);
        $runId = $input->option('supervisor-run-id');
        if ($runId !== null && (!is_string($runId) || preg_match('/\A[a-f0-9]{32}\z/D', $runId) !== 1)) {
            throw new InvalidWorkerConfigurationException('--supervisor-run-id is invalid.');
        }
        $notBefore = $input->option('not-before');
        $notBefore = is_int($notBefore) ? $notBefore : Time::milliseconds((new SystemClock())->now());
        if ($notBefore < 0) {
            throw new InvalidWorkerConfigurationException('--not-before must be a Unix time in milliseconds.');
        }
        $token->addSource(new ControlDirectoryStopSource($directory, $workerId, $notBefore));
        if (is_string($supervisorId)) {
            WorkerId::assertValid($supervisorId);
            $timeout = WorkerOptionDefinitions::integer($input->option('supervisor-timeout'), 30);
            if ($timeout < 2 || $timeout > 3_600) {
                throw new InvalidWorkerConfigurationException('--supervisor-timeout must be between 2 and 3600 seconds.');
            }
            $token->addSource(new SupervisorHeartbeatStopSource($directory, $supervisorId, $timeout * 1000, runId: $runId));
        } elseif ($runId !== null) {
            throw new InvalidWorkerConfigurationException('--supervisor-run-id needs --supervisor-id.');
        }

        return [new ControlDirectoryObserver($directory, $queues, $this->mode->value)];
    }
}
