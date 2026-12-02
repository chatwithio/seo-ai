<?php

namespace App\Console\Commands;

use App\Services\CustomerActionAlerts;
use Illuminate\Console\Command;

class SendCustomerActionAlerts extends Command
{
    protected $signature = 'seo:send-customer-action-alerts';

    protected $description = 'Send pending customer emails for actionable SEO automation problems';

    public function handle(CustomerActionAlerts $alerts): int
    {
        $count = $alerts->deliverDue();
        $this->info("Customer action emails sent: {$count}");

        return self::SUCCESS;
    }
}
