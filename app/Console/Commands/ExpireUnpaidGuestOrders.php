<?php

namespace App\Console\Commands;

use App\Services\GuestCheckoutService;
use Illuminate\Console\Command;

class ExpireUnpaidGuestOrders extends Command
{
    protected $signature = 'app:expire-unpaid-guest-orders';

    protected $description = 'Cancel guest marketplace orders that were not paid in time and return their stock.';

    public function handle(GuestCheckoutService $guests): int
    {
        $this->info("Expired {$guests->expireUnpaid()} unpaid guest purchase(s).");

        return self::SUCCESS;
    }
}
