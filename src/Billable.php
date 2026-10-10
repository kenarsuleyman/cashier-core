<?php

namespace CashierCore;

use CashierCore\Concerns\AllowsCoupons;
use CashierCore\Concerns\ManagesBalance;
use CashierCore\Concerns\ManagesCustomer;
use CashierCore\Concerns\ManagesInvoices;
use CashierCore\Concerns\ManagesPaymentMethods;
use CashierCore\Concerns\ManagesSubscriptions;
use CashierCore\Concerns\PerformsCharges;

trait Billable
{
    use AllowsCoupons;
    use ManagesBalance;
    use ManagesCustomer;
    use ManagesInvoices;
    use ManagesPaymentMethods;
    use ManagesSubscriptions;
    use PerformsCharges;

    public function initializeBillable(): void
    {
        $this->mergeCasts(['trial_ends_at' => 'datetime']);
    }
}
