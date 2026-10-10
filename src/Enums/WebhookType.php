<?php

namespace CashierCore\Enums;

enum WebhookType: string
{
    case PaymentSucceeded = 'payment_succeeded';
    case PaymentFailed = 'payment_failed';
    case Refunded = 'refunded';
    case Chargeback = 'chargeback';
    case Other = 'other';
}
