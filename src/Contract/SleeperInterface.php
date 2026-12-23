<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Workers\StopToken;

/** Waits without busy polling and returns early once the stop token is requested. */
interface SleeperInterface
{
    public function sleep(int $milliseconds, StopToken $token): void;
}
