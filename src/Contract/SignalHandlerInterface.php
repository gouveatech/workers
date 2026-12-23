<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Workers\StopToken;

/** Turns operating-system stop signals into a cooperative stop request. */
interface SignalHandlerInterface
{
    public function install(StopToken $token): void;

    /** Restore the handlers that were active before install(). */
    public function uninstall(): void;

    /** Human-readable list of the signals or console events this handler turns into a stop. */
    public function describe(): string;
}
