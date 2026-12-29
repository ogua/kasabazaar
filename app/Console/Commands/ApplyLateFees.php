<?php

namespace App\Console\Commands;

use App\Models\Shipment;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\LateFeeService;
use App\Services\Billing\PaymentReminderService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * Charges the one-off late fee on shipments not paid in full by their due date and tells the
 * sender. Safe to re-run: a shipment is only ever charged once.
 */
class ApplyLateFees extends Command
{
    protected $signature = 'app:apply-late-fees {--dry-run : List who would be charged without charging or messaging anyone}';

    protected $description = 'Charge the one-time late fee on shipments not paid in full by their due date';

    public function handle(LateFeeService $lateFees, PaymentReminderService $reminders): int
    {
        if (! BillingSettings::lateFeeEnabled()) {
            $this->info('Late fees are switched off.');

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');

        if (! $dryRun) {
            // Money already taken by Paystack but not recorded yet must count first.
            $this->callSilent('app:reconcile-shipment-payments');
            $this->fillMissingDueDates();
        }

        $rows = [];

        foreach (LateFeeService::due()->with('client')->lazyById(100) as $shipment) {
            $fee = $dryRun ? LateFeeService::feeFor($shipment) : $lateFees->assess($shipment);

            if ($fee <= 0) {
                continue;
            }

            if (! $dryRun) {
                $reminders->send($shipment->refresh(), PaymentReminderService::LATE_FEE_STAGE);
            }

            $rows[] = [
                $shipment->shipping_reference,
                $shipment->client?->name,
                $shipment->payment_due_at->toDateString(),
                number_format($shipment->outstanding_balance, 2),
                number_format($fee, 2),
            ];
        }

        $this->table(['Shipment', 'Client', 'Due', 'Balance $', 'Fee $'], $rows);
        $this->info(($dryRun ? 'Would charge ' : 'Charged ').count($rows).' late fee(s).');

        return self::SUCCESS;
    }

    /**
     * A shipment covered by the rules but priced before they were installed, or in bulk, has
     * no due date yet: it gets the normal one, counted from when it was created.
     */
    private function fillMissingDueDates(): void
    {
        Shipment::query()
            ->where('created_at', '>=', BillingSettings::effectiveFrom())
            ->whereNull('payment_due_at')
            ->where('total', '>', 0)
            ->lazyById(100)
            ->each(function (Shipment $shipment): void {
                $dueAt = Carbon::parse($shipment->created_at)->addDays(BillingSettings::lateFeeDays())->endOfDay()->startOfSecond();
                $shipment->forceFill(['payment_due_at' => $dueAt])->save();
            });
    }
}
