<?php

namespace App\Services\Billing;

use App\Enums\ShippingStatus;
use App\Models\PaymentReminder;
use App\Models\Shipment;
use App\Models\User;
use App\Services\ShipmentNotifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Payment reminders to the sender of a shipment. Each stage goes out once: its row is written
 * first, and the unique key on (shipment, stage) stops a second run from sending it again.
 */
class PaymentReminderService
{
    public const LATE_FEE_STAGE = 'late_fee';

    /**
     * Stage => [days from the due date, notification event].
     *
     * @var array<string, array{0: int, 1: string}>
     */
    public const STAGES = [
        'before_7' => [-7, 'payment_reminder'],
        'due' => [0, 'payment_due'],
        'overdue_15' => [15, 'payment_overdue'],
        'overdue_30' => [30, 'payment_overdue'],
    ];

    /** Days a missed stage may still go out, so an outage doesn't lose or badly delay one. */
    private const CATCH_UP_DAYS = 3;

    /**
     * The stage a shipment is at today, or null when no reminder is due.
     */
    public static function stageFor(Shipment $shipment): ?string
    {
        if ($shipment->payment_due_at === null) {
            return null;
        }

        $daysPastDue = (int) $shipment->payment_due_at->copy()->startOfDay()->diffInDays(now()->startOfDay(), false);

        foreach (self::STAGES as $stage => [$day]) {
            // The due-day message must not arrive after the due day: the fee notice takes over.
            $window = $stage === 'due' ? 0 : self::CATCH_UP_DAYS - 1;

            if ($daysPastDue >= $day && $daysPastDue <= $day + $window) {
                return $stage;
            }
        }

        return null;
    }

    /**
     * The reminders to send today that have not gone out yet.
     *
     * @return Collection<int, array{shipment: Shipment, stage: string}>
     */
    public function pending(): Collection
    {
        return self::owing()
            ->where('created_at', '>=', BillingSettings::effectiveFrom())
            ->whereNotNull('payment_due_at')
            ->whereBetween('payment_due_at', [now()->subDays(40), now()->addDays(8)])
            ->with(['client', 'paymentReminders'])
            ->get()
            ->map(fn (Shipment $shipment): array => ['shipment' => $shipment, 'stage' => self::stageFor($shipment)])
            ->filter(fn (array $row): bool => $row['stage'] !== null
                && ! $row['shipment']->paymentReminders->contains('stage', $row['stage']))
            ->values();
    }

    /**
     * Every shipment with money outstanding, whatever its date.
     *
     * @return Builder<Shipment>
     */
    public static function owing(): Builder
    {
        return Shipment::query()
            ->where('status', '<>', ShippingStatus::cancelled->value)
            ->whereRaw('total - paid >= 0.01');
    }

    /**
     * Send one scheduled stage. Returns false when it had already gone out or nothing is owed.
     */
    public function send(Shipment $shipment, string $stage): bool
    {
        $event = $stage === self::LATE_FEE_STAGE ? 'late_fee_applied' : (self::STAGES[$stage][1] ?? 'payment_overdue');

        return $this->record($shipment, $stage, $event);
    }

    /**
     * A reminder staff send themselves, for any shipment still owing, at most once a day.
     */
    public function sendManually(Shipment $shipment, ?User $by = null): bool
    {
        $overdue = $shipment->payment_due_at?->isPast() ?? $shipment->created_at->lt(now()->subDays(BillingSettings::lateFeeDays()));

        return $this->record($shipment, 'manual-'.now()->toDateString(), $overdue ? 'payment_overdue' : 'payment_reminder', $by);
    }

    private function record(Shipment $shipment, string $stage, string $event, ?User $by = null): bool
    {
        $balance = $shipment->outstanding_balance;

        if ($balance <= 0) {
            return false;
        }

        $reminder = PaymentReminder::query()->createOrFirst(
            ['shipment_id' => $shipment->id, 'stage' => $stage],
            ['balance_usd' => $balance, 'sent_by' => $by?->id, 'sent_at' => now()],
        );

        if (! $reminder->wasRecentlyCreated) {
            return false;
        }

        ShipmentNotifier::sent($shipment, $event);

        return true;
    }
}
