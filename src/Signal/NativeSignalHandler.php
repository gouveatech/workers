<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Signal;

use GouveaTech\Workers\Contract\SignalHandlerInterface;

final class NativeSignalHandler
{
    private function __construct()
    {
    }

    /** ext-pcntl on POSIX, console events on Windows, otherwise no signal integration. */
    public static function forPlatform(bool $secondSignalForcesExit = true): SignalHandlerInterface
    {
        if (PcntlSignalHandler::isSupported()) {
            return new PcntlSignalHandler($secondSignalForcesExit);
        }
        if (WindowsConsoleSignalHandler::isSupported()) {
            return new WindowsConsoleSignalHandler($secondSignalForcesExit);
        }

        return new NullSignalHandler();
    }
}
