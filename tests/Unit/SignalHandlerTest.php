<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Tests\Unit;

use GouveaTech\Workers\Signal\NativeSignalHandler;
use GouveaTech\Workers\Signal\NullSignalHandler;
use GouveaTech\Workers\Signal\PcntlSignalHandler;
use GouveaTech\Workers\Signal\WindowsConsoleSignalHandler;
use GouveaTech\Workers\StopReason;
use GouveaTech\Workers\StopToken;
use PHPUnit\Framework\TestCase;

final class SignalHandlerTest extends TestCase
{
    public function testTheFirstSignalRequestsAStopAndTheSecondForcesTheExit(): void
    {
        $exits = [];
        $exit = static function (int $code) use (&$exits): void {
            $exits[] = $code;
        };
        foreach ([new PcntlSignalHandler(true, $exit), new WindowsConsoleSignalHandler(true, $exit)] as $handler) {
            $token = new StopToken();
            $handler->receive(15);
            self::assertFalse($token->isRequested(), 'not installed: ignored');
            $this->installForTest($handler, $token);
            $handler->receive(15);
            self::assertTrue($token->isRequested());
            self::assertSame(StopReason::STOP_REQUESTED, $token->reason());
            $handler->receive(15);
            $handler->uninstall();
        }

        self::assertSame([143, 130], $exits, '128 + SIGTERM on POSIX; 130 for a Windows console event');
    }

    public function testForcedExitCanBeDisabled(): void
    {
        $exits = [];
        $handler = new PcntlSignalHandler(false, static function (int $code) use (&$exits): void {
            $exits[] = $code;
        });
        $token = new StopToken();
        $this->installForTest($handler, $token);
        $handler->receive(2);
        $handler->receive(2);
        $handler->uninstall();

        self::assertSame([], $exits);
        self::assertTrue($token->isRequested());
    }

    public function testThePlatformHandlerMatchesWhatThisPhpCanDeliver(): void
    {
        $handler = NativeSignalHandler::forPlatform();
        if (PcntlSignalHandler::isSupported()) {
            self::assertInstanceOf(PcntlSignalHandler::class, $handler);
            $token = new StopToken();
            $previous = pcntl_signal_get_handler(SIGTERM);
            $handler->install($token);
            self::assertNotSame($previous, pcntl_signal_get_handler(SIGTERM));
            if (function_exists('posix_kill') && function_exists('posix_getpid')) {
                posix_kill(posix_getpid(), SIGTERM);
                for ($i = 0; $i < 100 && !$token->isRequested(); $i++) {
                    usleep(1_000);
                }
                self::assertTrue($token->isRequested(), 'a real SIGTERM reached the handler');
            }
            $handler->uninstall();
            self::assertSame($previous, pcntl_signal_get_handler(SIGTERM), 'the previous handler is restored');
        } elseif (WindowsConsoleSignalHandler::isSupported()) {
            self::assertInstanceOf(WindowsConsoleSignalHandler::class, $handler);
            self::assertSame('Ctrl+C and Ctrl+Break (Windows console)', $handler->describe());
        } else {
            self::assertInstanceOf(NullSignalHandler::class, $handler);
        }
    }

    private function installForTest(PcntlSignalHandler|WindowsConsoleSignalHandler $handler, StopToken $token): void
    {
        if ($handler::isSupported()) {
            try {
                $handler->install($token);

                return;
            } catch (\GouveaTech\Workers\Exception\WorkerException) {
                // No console attached (Windows service or CI runner): exercise the rule through reflection below.
            }
        }
        $property = new \ReflectionProperty($handler, 'token');
        $property->setValue($handler, $token);
    }
}
