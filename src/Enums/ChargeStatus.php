<?php

namespace CashierCore\Enums;

/**
 * Outcome of a gateway charge attempt.
 */
enum ChargeStatus: string
{
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    /** The customer must complete 3DS or a hosted page (on-session). */
    case RequiresAction = 'requires_action';
    /** Timeout / 5xx / unverifiable response: the outcome must be reconciled before retrying. */
    case Unknown = 'unknown';
    case Pending = 'pending';
}
