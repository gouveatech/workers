<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Integration\Console;

use Closure;
use GouveaTech\Console\CommandInterface;
use GouveaTech\Console\CommandRegistry;
use GouveaTech\Workers\Contract\ProcessLauncherInterface;
use GouveaTech\Workers\Contract\SignalHandlerInterface;
use GouveaTech\Workers\Contract\SupervisorObserverInterface;
use GouveaTech\Workers\Supervisor\NativeProcessLauncher;
use GouveaTech\Workers\WorkerFactory;
use GouveaTech\Workers\WorkerMode;

/** Registers workers:run, workers:once, workers:drain, workers:supervise, workers:stop and workers:status. */
final class WorkerCommands
{
    private function __construct()
    {
    }

    /**
     * @param list<SupervisorObserverInterface> $supervisorObservers
     * @param (Closure(): SignalHandlerInterface)|null $signals
     */
    public static function register(
        CommandRegistry $registry,
        WorkerFactory $workers,
        WorkerConsoleSettings $settings,
        array $supervisorObservers = [],
        ProcessLauncherInterface $launcher = new NativeProcessLauncher(),
        ?Closure $signals = null,
    ): CommandRegistry {
        foreach ([WorkerMode::CONTINUOUS, WorkerMode::ONCE, WorkerMode::DRAIN] as $mode) {
            $registry->register(
                RunWorkerCommand::definition($mode),
                static fn (): CommandInterface => new RunWorkerCommand($mode, $workers, $settings, $signals),
            );
        }
        $registry->register(
            SuperviseCommand::definition(),
            static fn (): CommandInterface => new SuperviseCommand($settings, $supervisorObservers, $launcher, $workers->runtime(), $signals),
        );
        $registry->register(StopCommand::definition(), static fn (): CommandInterface => new StopCommand($settings));
        $registry->register(StatusCommand::definition(), static fn (): CommandInterface => new StatusCommand($settings));

        return $registry;
    }
}
