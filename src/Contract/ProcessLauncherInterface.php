<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Contract;

use GouveaTech\Workers\Supervisor\ProcessSpecification;

interface ProcessLauncherInterface
{
    public function launch(ProcessSpecification $specification): ProcessHandleInterface;
}
