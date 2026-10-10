<?php

namespace CashierCore\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case RequiresAction = 'requires_action';
    /** Sent to the gateway; the outcome is not known yet. Never re-send while processing. */
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Canceled = 'canceled';

    public function isFinal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed, self::Canceled], true);
    }
}
