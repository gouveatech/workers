<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Recovery;

/** Which driver operation failed, and the exception class only: driver messages can contain host names. */
final class DriverFailure
{
    public function __construct(public readonly DriverOperation $operation, public readonly string $exceptionType)
    {
    }
}
