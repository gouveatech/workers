<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Internal;

use Throwable;

/** @internal Safe diagnostics: exception class names only, never messages, which can carry secrets. */
final class Diagnostics
{
    private function __construct()
    {
    }

    public static function typeOf(Throwable $failure): string
    {
        $type = get_class($failure);

        return preg_match('/\A[A-Za-z_][A-Za-z0-9_\\\\]{0,190}\z/D', $type) === 1 ? $type : 'UnclassifiedThrowable';
    }
}
