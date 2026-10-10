<?php

namespace CashierCore\Gateway\Data;

use LogicException;

/**
 * Raw card data. Handling it puts the application in PCI DSS scope (SAQ D):
 * it is never logged, serialized, cached or queued.
 */
final readonly class CardData
{
    public function __construct(
        #[\SensitiveParameter] public string $number,
        public string $holderName,
        public string $expiryMonth,
        public string $expiryYear,
        #[\SensitiveParameter] public ?string $cvc = null,
        public ?string $alias = null,
    ) {
    }

    public function digits(): string
    {
        return preg_replace('/\D/', '', $this->number);
    }

    public function lastFour(): string
    {
        return substr($this->digits(), -4);
    }

    public function bin(): string
    {
        return substr($this->digits(), 0, 8);
    }

    public function __debugInfo(): array
    {
        return [
            'number' => '**** '.$this->lastFour(),
            'holderName' => $this->holderName,
            'expiry' => $this->expiryMonth.'/'.$this->expiryYear,
        ];
    }

    public function __serialize(): array
    {
        throw new LogicException('Card data must never be serialized.');
    }
}
