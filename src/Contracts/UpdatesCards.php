<?php

namespace CashierCore\Contracts;

use CashierCore\Gateway\Data\CardToken;

interface UpdatesCards
{
    /**
     * Update a stored card's expiry or holder name. May return a new token.
     */
    public function updateCard(CardToken $card, ?int $expiryMonth = null, ?int $expiryYear = null, ?string $holderName = null): CardToken;
}
