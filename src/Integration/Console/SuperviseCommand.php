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
use GouveaTech\Workers\Contract\ProcessLauncherInterface;
use GouveaTech\Workers\Contract\SignalHandlerInterface;
use GouveaTech\Workers\Contract\SupervisorObserverInterface;
use GouveaTech\Workers\Control\ControlDirectory;
use GouveaTech\Workers\Exception\ControlDirectoryException;
use GouveaTech\Workers\Exception\InvalidWorkerConfigurationException;
use GouveaTech\Workers\Exception\SupervisorAlreadyRunningException;
use GouveaTech\Workers\Exception\WorkerException;
use GouveaTech\Workers\Runtime\WorkerRuntime;
use GouveaTech\Workers\Signal\NativeSignalHandler;
use GouveaTech\Workers\Signal\NullSignalHandler;
use GouveaTech\Workers\StopToken;
use GouveaTech\Workers\Supervisor\NativeProcessLauncher;
use GouveaTech\Workers\Supervisor\ProcessSpecification;
use GouveaTech\Workers\Supervisor\Supervisor;
use GouveaTech\Workers\Supervisor\SupervisorExitCode;
use GouveaTech\Workers\Supervisor\SupervisorOptions;

/** workers:supervise: keep a pool of workers:run processes alive. */
final class SuperviseCommand implements CommandInterface
{
    /** @var Closure(): SignalHandlerInterface */
    private readonly Closure $signals;

    /**
     * @param list<SupervisorObserverInterface> $observers
     * @param (Closure(): SignalHandlerInterface)|null $signals
     */
    public function __construct(
        private readonly WorkerConsoleSettings $settings,
        private readonly array $observers = [],
        private readonly ProcessLauncherInterface $launcher = new NativeProcessLauncher(),
        private readonly ?WorkerRuntime $runtime = null,
        ?Closure $signals = null,
    ) {
        $this->signals = $signals ?? static fn (): SignalHandlerInterface => NativeSignalHandler::forPlatform();
    }

    public static function definition(): CommandDefinition
    {
        return new CommandDefinition('workers:supervise', 'Run and supervise a pool of local worker processes.', [], array_merge(
            WorkerOptionDefinitions::worker(),
            [
                new OptionDefinition('processes', ValueType::INTEGER, 'p', default: 1, description: 'Number of worker processes (1-64).'),
                new OptionDefinition('supervisor-id', ValueType::STRING, default: 'supervisor', description: 'Supervisor ID; prefixes the worker IDs.'),
                new OptionDefinition('control-dir', ValueType::STRING, description: 'Control directory (required unless configured).'),
                new OptionDefinition('graceful-timeout', ValueType::INTEGER, default: 30, description: 'Seconds a worker may take to stop before it is terminated.'),
                new OptionDefinition('max-restarts', ValueType::INTEGER, default: 10, description: 'Crashes tolerated within the restart window.'),
                new OptionDefinition('restart-window', ValueType::INTEGER, default: 60, description: 'Restart window in seconds.'),
                new OptionDefinition('heartbeat-timeout', ValueType::INTEGER, default: 30, description: 'Seconds without a heartbeat after which workers stop on their own.'),
            ],
        ));
    }

    public function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $workerOptions = WorkerOptionDefinitions::parse($input, $this->settings->defaultQueues);
            $path = $input->option('control-dir');
            $path = is_string($path) ? $path : $this->settings->controlDirectory;
            if ($path === null) {
                throw new InvalidWorkerConfigurationException('workers:supervise needs a control directory.');
            }
            $directory = ControlDirectory::open($path);
            $command = array_merge($this->settings->entryCommand, ['workers:run'], WorkerOptionDefinitions::arguments($workerOptions));
            $options = new SupervisorOptions(
                new ProcessSpecification($command, $this->settings->workingDirectory, [], $this->settings->childOutput),
                processes: WorkerOptionDefinitions::integer($input->option('processes'), 1),
                supervisorId: WorkerOptionDefinitions::string($input->option('supervisor-id'), 'supervisor'),
                gracefulTimeoutSeconds: WorkerOptionDefinitions::integer($input->option('graceful-timeout'), 30),
                maxRestarts: WorkerOptionDefinitions::integer($input->option('max-restarts'), 10),
                restartWindowSeconds: WorkerOptionDefinitions::integer($input->option('restart-window'), 60),
                heartbeatTimeoutSeconds: WorkerOptionDefinitions::integer($input->option('heartbeat-timeout'), 30),
            );
        } catch (InvalidWorkerConfigurationException|ControlDirectoryException $invalid) {
            $output->writeLine($invalid->getMessage(), OutputChannel::STDERR);

            return SupervisorExitCode::USAGE->value;
        }
        $token = new StopToken();
        $signals = ($this->signals)();
        try {
            $signals->install($token);
        } catch (WorkerException) {
            $signals = new NullSignalHandler();
        }
        try {
            $result = (new Supervisor($options, $directory, $this->launcher, $this->runtime, $this->observers))->run($token);
        } catch (ControlDirectoryException|SupervisorAlreadyRunningException $failure) {
            $output->writeLine($failure->getMessage(), OutputChannel::STDERR);

            return SupervisorExitCode::SOFTWARE->value;
        } finally {
            $signals->uninstall();
        }
        $output->writeLine(sprintf(
            'Supervisor %s stopped: %s (exit %d). Launches: %d, restarts: %d, crashes: %d, graceful stops: %d, terminated: %d.',
            $options->supervisorId,
            $result->reason->value,
            $result->exitCode()->value,
            $result->launches,
            $result->restarts,
            $result->crashes,
            $result->gracefulStops,
            $result->forcedKills,
        ));

        return $result->exitCode()->value;
    }
}
