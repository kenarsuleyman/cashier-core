<?php

namespace CashierCore\Enums;

enum DeclineType: string
{
    /** Temporary (insufficient funds, do not honour): retrying later may succeed. */
    case Soft = 'soft';
    /** Permanent (stolen/lost/expired/invalid card): do not retry until the card changes. */
    case Hard = 'hard';
    /** The bank requires customer authentication (3DS). */
    case Authentication = 'authentication';
}
