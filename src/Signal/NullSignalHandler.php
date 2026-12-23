<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Signal;

use GouveaTech\Workers\Contract\SignalHandlerInterface;
use GouveaTech\Workers\StopToken;

/** No operating-system integration; stop through the control directory or the token itself. */
final class NullSignalHandler implements SignalHandlerInterface
{
    public function install(StopToken $token): void
    {
    }

    public function uninstall(): void
    {
    }

    public function describe(): string
    {
        return 'none (use the control directory to stop this process)';
    }
}
