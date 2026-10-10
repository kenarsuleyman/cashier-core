<?php

namespace CashierCore\Gateway\Data;

use InvalidArgumentException;
use Money\Currencies\ISOCurrencies;
use Money\Currency;

/**
 * An amount in the currency's minor unit (kuruş, cents).
 */
final readonly class Money
{
    public string $currency;

    public function __construct(public int $amount, string $currency)
    {
        $this->currency = strtoupper($currency);
    }

    public static function of(int $amount, string $currency): self
    {
        return new self($amount, $currency);
    }

    /**
     * Parse a decimal string returned by a gateway ("10.5", "10.50") into minor units.
     */
    public static function fromDecimal(string|int|float $amount, string $currency): self
    {
        $exponent = self::exponent($currency);
        $amount = is_float($amount) ? sprintf('%.8F', $amount) : trim((string) $amount);

        if (! preg_match('/^-?\d+(\.\d+)?$/', $amount)) {
            throw new InvalidArgumentException("Invalid decimal amount [{$amount}].");
        }

        $negative = str_starts_with($amount, '-');
        [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-')), 2, '');

        // Round half up on the first extra digit.
        $digits = str_pad($fraction, $exponent + 1, '0');
        $minor = (int) $whole * (10 ** $exponent) + (int) substr($digits, 0, $exponent);

        if ((int) $digits[$exponent] >= 5) {
            $minor++;
        }

        return new self($negative ? -$minor : $minor, $currency);
    }

    /**
     * Format as a plain decimal without trailing zeros: 1050 => "10.5", 1000 => "10".
     */
    public function toDecimalString(bool $trimZeros = true): string
    {
        $exponent = self::exponent($this->currency);
        $abs = abs($this->amount);
        $sign = $this->amount < 0 ? '-' : '';

        if ($exponent === 0) {
            return $sign.$abs;
        }

        $divisor = 10 ** $exponent;
        $decimal = sprintf('%s%d.%0'.$exponent.'d', $sign, intdiv($abs, $divisor), $abs % $divisor);

        return $trimZeros ? rtrim(rtrim($decimal, '0'), '.') : $decimal;
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount + $other->amount, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->amount - $other->amount, $this->currency);
    }

    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    public function isPositive(): bool
    {
        return $this->amount > 0;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->amount === $other->amount;
    }

    public static function exponent(string $currency): int
    {
        static $currencies;

        $currencies ??= new ISOCurrencies;

        return $currencies->subunitFor(new Currency(strtoupper($currency)));
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new InvalidArgumentException("Currency mismatch: {$this->currency} vs {$other->currency}.");
        }
    }
}
