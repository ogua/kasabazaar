<?php

namespace App\Console\Commands;

use App\Services\Billing\PaymentReminderService;
use Illuminate\Console\Command;

/**
 * Reminds senders of an unpaid balance: a week before it is due, on the due day, and 15 and
 * 30 days after. Only shipments covered by the 2027 rules; older debts are chased by staff
 * from the Payment Defaulters page.
 */
class SendPaymentReminders extends Command
{
    protected $signature = 'app:send-payment-reminders {--dry-run : List who would be reminded without sending anything}';

    protected $description = 'Send due and overdue payment reminders to shipment senders';

    public function handle(PaymentReminderService $reminders): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rows = [];

        foreach ($reminders->pending() as ['shipment' => $shipment, 'stage' => $stage]) {
            if (! $dryRun && ! $reminders->send($shipment, $stage)) {
                continue;
            }

            $rows[] = [
                $shipment->shipping_reference,
                $shipment->client?->name,
                $stage,
                $shipment->payment_due_at->toDateString(),
                number_format($shipment->outstanding_balance, 2),
            ];
        }

        $this->table(['Shipment', 'Client', 'Reminder', 'Due', 'Balance $'], $rows);
        $this->info(($dryRun ? 'Would send ' : 'Sent ').count($rows).' reminder(s).');

        return self::SUCCESS;
    }
}
