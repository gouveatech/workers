<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Signal;

use Closure;
use GouveaTech\Workers\Contract\SignalHandlerInterface;
use GouveaTech\Workers\Exception\WorkerException;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\StopToken;

/**
 * POSIX signals through ext-pcntl with asynchronous dispatch. The first SIGTERM, SIGINT or SIGQUIT requests a
 * cooperative stop: the current job finishes and no new job is reserved. A second signal ends the process at
 * once with 128 + the signal number (130 for SIGINT, 143 for SIGTERM) when forced exit is enabled; the job then
 * in progress is not acknowledged and is delivered again after its lease expires.
 */
final class PcntlSignalHandler implements SignalHandlerInterface
{
    /** @var array<int, mixed> */
    private array $previous = [];
    private ?bool $previousAsync = null;
    private ?StopToken $token = null;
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
        return function_exists('pcntl_signal') && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal_get_handler') && defined('SIGTERM');
    }

    /**
     * Only call after isSupported(): the constants exist only with ext-pcntl.
     *
     * @return list<int>
     */
    private static function signals(): array
    {
        return [SIGTERM, SIGINT, SIGQUIT];
    }

    public function install(StopToken $token): void
    {
        if (!self::isSupported()) {
            throw new WorkerException('POSIX signal handling needs ext-pcntl.');
        }
        if ($this->token !== null) {
            throw new WorkerException('The signal handler is already installed.');
        }
        $this->token = $token;
        $this->received = 0;
        $this->previousAsync = pcntl_async_signals(true);
        foreach (self::signals() as $signal) {
            $this->previous[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (int $signal): void {
                $this->receive($signal);
            });
        }
    }

    /** Entry point of the operating-system handler; public so the first/second-signal rule can be tested. */
    public function receive(int $signal): void
    {
        if ($this->token === null) {
            return;
        }
        $this->received++;
        if ($this->received > 1 && $this->secondSignalForcesExit) {
            ($this->exit)(128 + $signal);

            return;
        }
        $this->token->request(StopReason::STOP_REQUESTED);
    }

    public function uninstall(): void
    {
        if ($this->token === null) {
            return;
        }
        foreach ($this->previous as $signal => $handler) {
            pcntl_signal($signal, is_callable($handler) || is_int($handler) ? $handler : SIG_DFL);
        }
        if ($this->previousAsync !== null) {
            pcntl_async_signals($this->previousAsync);
        }
        $this->previous = [];
        $this->previousAsync = null;
        $this->token = null;
    }

    public function describe(): string
    {
        return 'SIGTERM, SIGINT and SIGQUIT (ext-pcntl)';
    }
}
