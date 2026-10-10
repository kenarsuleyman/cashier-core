<?php

namespace CashierCore\Concerns;

use CashierCore\Enums\ProrationBehavior;

trait Prorates
{
    protected ProrationBehavior $prorationBehavior = ProrationBehavior::CreateProrations;

    /**
     * Do not prorate the next change.
     */
    public function noProrate(): static
    {
        $this->prorationBehavior = ProrationBehavior::None;

        return $this;
    }

    /**
     * Prorate the next change; the prorations are billed with the next invoice.
     */
    public function prorate(): static
    {
        $this->prorationBehavior = ProrationBehavior::CreateProrations;

        return $this;
    }

    /**
     * Prorate the next change and invoice it immediately.
     */
    public function alwaysInvoice(): static
    {
        $this->prorationBehavior = ProrationBehavior::AlwaysInvoice;

        return $this;
    }

    public function setProrationBehavior(ProrationBehavior|string $behavior): static
    {
        $this->prorationBehavior = $behavior instanceof ProrationBehavior ? $behavior : ProrationBehavior::from($behavior);

        return $this;
    }

    public function prorationBehavior(): ProrationBehavior
    {
        return $this->prorationBehavior;
    }

    protected function resetProrationBehavior(): void
    {
        $this->prorationBehavior = ProrationBehavior::CreateProrations;
    }
}
