<?php

namespace App\Console\Commands;

use App\Models\Shipment;
use App\Notifications\PaymentDefaultersDigest;
use App\Services\AdminAlertRecipients;
use App\Services\Billing\PaymentReminderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Notification;

/**
 * Weekly summary for staff of who owes money: totals by age, shipments that became overdue in
 * the last week, and the largest overdue balances.
 */
class SendPaymentDefaultersDigest extends Command
{
    protected $signature = 'app:payment-defaulters-digest {--dry-run : Show the figures without emailing them}';

    protected $description = 'Email staff a weekly summary of overdue shipment balances';

    public function handle(): int
    {
        $overdue = PaymentReminderService::owing()
            ->with('client')
            ->get()
            ->filter(fn (Shipment $shipment): bool => $shipment->daysOverdue() > 0)
            ->values();

        if ($overdue->isEmpty()) {
            $this->info('Nobody is overdue.');

            return self::SUCCESS;
        }

        $summary = [
            'count' => $overdue->count(),
            'total' => $overdue->sum(fn (Shipment $shipment): float => $shipment->balanceFromPaid()),
            'late_fees' => $overdue->sum(fn (Shipment $shipment): float => (float) $shipment->late_fee),
        ];
        $new = $overdue->filter(fn (Shipment $shipment): bool => $shipment->daysOverdue() <= 7)->sortByDesc(fn (Shipment $shipment): float => $shipment->balanceFromPaid());
        $largest = $overdue->sortByDesc(fn (Shipment $shipment): float => $shipment->balanceFromPaid())->take(15);

        $this->info("{$summary['count']} overdue shipment(s) owing \$".number_format($summary['total'], 2).", {$new->count()} of them new this week.");

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $emails = AdminAlertRecipients::emails();

        if ($emails === []) {
            $this->warn('No admin alert email is set (SMS Settings page), so nothing was sent.');

            return self::SUCCESS;
        }

        Notification::route('mail', $emails)->notify(new PaymentDefaultersDigest(
            $summary,
            $new->take(25)->map(PaymentDefaultersDigest::line(...))->values()->all(),
            $largest->map(PaymentDefaultersDigest::line(...))->values()->all(),
        ));

        return self::SUCCESS;
    }
}
