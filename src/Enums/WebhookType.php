<?php

namespace CashierCore\Enums;

enum WebhookType: string
{
    case PaymentSucceeded = 'payment_succeeded';
    case PaymentFailed = 'payment_failed';
    /** A refund settled (or a refund made outside Cashier, when it carries a refund id). */
    case Refunded = 'refunded';
    /** A pending refund was rejected. */
    case RefundFailed = 'refund_failed';
    case Chargeback = 'chargeback';
    case Other = 'other';
}
