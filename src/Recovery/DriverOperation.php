<?php

declare(strict_types=1);

namespace GouveaTech\Workers\Recovery;

enum DriverOperation: string
{
    case CONNECT = 'connect';
    case MODE = 'mode';
    case ENQUEUE = 'enqueue';
    case RESERVE = 'reserve';
    case ACKNOWLEDGE = 'acknowledge';
    case RENEW = 'renew';
    case RELEASE = 'release';
    case FAIL = 'fail';
    case RECOVER = 'recover';
    case LIST_FAILED = 'list_failed';
    case RETRY_FAILED = 'retry_failed';

    /**
     * Whether the failure happened while a job was reserved: the acknowledgement, retry or dead-letter write may
     * or may not have been applied, so the message can be delivered again once its lease expires.
     */
    public function outcomeIsUncertain(): bool
    {
        return in_array($this, [self::ACKNOWLEDGE, self::RENEW, self::RELEASE, self::FAIL], true);
    }
}
