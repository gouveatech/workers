<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Internal;

use DateTimeImmutable;

/** @internal */
final class Time
{
    private function __construct()
    {
    }

    /** Unix time in milliseconds. */
    public static function milliseconds(DateTimeImmutable $at): int
    {
        return (int) $at->format('Uv');
    }
}
