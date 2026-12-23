<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Signal;

use Closure;
use GouveaTech\Workers\Contract\SignalHandlerInterface;
use GouveaTech\Workers\Exception\WorkerException;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\StopToken;

/**
 * Windows console events through sapi_windows_set_ctrl_handler(): Ctrl+C and Ctrl+Break request a cooperative
 * stop; a second event ends the process with exit code 130 when forced exit is enabled. Windows has no SIGTERM:
 * closing the console window, logging off, shutting down, Task Manager and TerminateProcess are not delivered
 * to PHP. Stop a worker that runs without a console, or from another process, through the control directory.
 */
final class WindowsConsoleSignalHandler implements SignalHandlerInterface
{
    private ?StopToken $token = null;
    private ?Closure $callback = null;
    private int $received = 0;
    /** @var Closure(int): void */
    private readonly Closure $exit;

    /** @param (Closure(int): void)|null $exit replaces exit() in tests */
    public function __construct(private readonly bool $secondSignalForcesExit = true, ?Closure $exit = null)
    {
        $this->exit = $exit ?? static function (int $code): void {
            exit($code);
        };
    }

    public static function isSupported(): bool
    {
        return PHP_OS_FAMILY === 'Windows' && PHP_SAPI === 'cli' && function_exists('sapi_windows_set_ctrl_handler');
    }

    public function install(StopToken $token): void
    {
        if (!self::isSupported()) {
            throw new WorkerException('Windows console events need the CLI on Windows.');
        }
        if ($this->token !== null) {
            throw new WorkerException('The console event handler is already installed.');
        }
        $callback = function (int $event): void {
            $this->receive($event);
        };
        $installed = $this->quietly(static fn (): bool => sapi_windows_set_ctrl_handler($callback, true));
        if (!$installed) {
            throw new WorkerException('This process has no console to receive Ctrl+C or Ctrl+Break.');
        }
        $this->token = $token;
        $this->callback = $callback;
        $this->received = 0;
    }

    /** Entry point of the console handler; public so the first/second-event rule can be tested. */
    public function receive(int $event): void
    {
        if ($this->token === null) {
            return;
        }
        $this->received++;
        if ($this->received > 1 && $this->secondSignalForcesExit) {
            ($this->exit)(130);

            return;
        }
        $this->token->request(StopReason::STOP_REQUESTED);
    }

    public function uninstall(): void
    {
        if ($this->token === null || $this->callback === null) {
            return;
        }
        $callback = $this->callback;
        $this->quietly(static fn (): bool => sapi_windows_set_ctrl_handler($callback, false));
        $this->token = null;
        $this->callback = null;
    }

    public function describe(): string
    {
        return 'Ctrl+C and Ctrl+Break (Windows console)';
    }

    /** @param Closure(): bool $operation */
    private function quietly(Closure $operation): bool
    {
        set_error_handler(static fn (): bool => true);
        try {
            return $operation();
        } catch (\Throwable) {
            return false;
        } finally {
            restore_error_handler();
        }
    }
}
