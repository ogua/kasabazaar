<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Notifications\UnsizedProducts;
use App\Services\AdminAlertRecipients;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Tells staff which products still have no item type, because without one an item has no size
 * and no usual goods value, so its import tax depends on someone typing the value in.
 */
class FlagUnsizedProducts extends Command
{
    protected $signature = 'app:flag-unsized-products {--dry-run : Count them without emailing anyone}';

    protected $description = 'Email staff the products that still need an item type or size';

    public function handle(): int
    {
        $count = Product::query()->needsSizeReview()->count();
        $this->info("{$count} product(s) need an item type or size.");

        $emails = AdminAlertRecipients::emails();

        if ($count === 0 || $emails === [] || $this->option('dry-run')) {
            return self::SUCCESS;
        }

        Notification::route('mail', $emails)->notify(
            new UnsizedProducts($count, Product::query()->needsSizeReview()->latest()->limit(20)->pluck('name')->all())
        );

        return self::SUCCESS;
    }
}
