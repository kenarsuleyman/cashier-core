<?php

namespace CashierCore\Gateway\Data;

final readonly class HealthCheck
{
    public function __construct(
        public string $name,
        public bool $ok,
        public string $message = '',
        /** A warning is reported but does not fail cashier:doctor. */
        public bool $warning = false,
    ) {
    }

    public static function pass(string $name, string $message = ''): self
    {
        return new self($name, true, $message);
    }

    public static function fail(string $name, string $message): self
    {
        return new self($name, false, $message);
    }

    public static function warn(string $name, string $message): self
    {
        return new self($name, true, $message, warning: true);
    }
}
