<?php

namespace App\Services\Billing;

use App\Enums\ShipmentPaymentAttemptStatus;
use App\Enums\ShippingStatus;
use App\Models\Payment;
use App\Models\Shipment;
use App\Models\ShipmentPaymentAttempt;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The one-off late fee on shipments not paid in full by their due date.
 *
 * It is a percentage of what was still owed at the end of the due day, going by the date each
 * payment was made rather than the date it was typed in. Once charged it can only come down:
 * a payment recorded late but made on time reduces or removes it, nothing ever raises it.
 */
class LateFeeService
{
    /**
     * Shipments whose due day is over, still owing, not yet charged and not waived.
     *
     * @return Builder<Shipment>
     */
    public static function due(): Builder
    {
        return Shipment::query()
            ->where('created_at', '>=', BillingSettings::effectiveFrom())
            ->whereNotNull('payment_due_at')
            ->where('payment_due_at', '<=', now()->subHours((int) config('billing.late_fee_grace_hours')))
            ->whereNull('late_fee_assessed_at')
            ->whereNull('late_fee_waived_at')
            ->where('status', '<>', ShippingStatus::cancelled->value)
            ->whereRaw('total > paid');
    }

    /**
     * The due date a shipment gets when it is first priced, or null when the rules don't cover it.
     */
    public static function dueDateFor(Shipment $shipment): ?Carbon
    {
        if (! BillingSettings::covers($shipment)) {
            return null;
        }

        return now()->addDays(BillingSettings::lateFeeDays())->endOfDay()->startOfSecond();
    }

    /**
     * What the fee would be for a shipment right now, whether or not it can be charged yet.
     */
    public static function feeFor(Shipment $shipment, ?float $percent = null): float
    {
        if ($shipment->payment_due_at === null) {
            return 0.0;
        }

        $owedBeforeFee = (float) $shipment->total - (float) $shipment->late_fee;

        $paidOnTime = (float) Payment::query()
            ->where('shipment_id', $shipment->id)
            ->whereRaw('COALESCE(paid_on, created_at) <= ?', [$shipment->payment_due_at->copy()->addHours((int) config('billing.late_fee_grace_hours'))])
            ->sum('amount');

        return round(max($owedBeforeFee - $paidOnTime, 0) * ($percent ?? BillingSettings::lateFeePercent()) / 100, 2);
    }

    /**
     * Charge the fee if it is due. Safe to run any number of times: the shipment row is locked
     * and re-checked, so it is charged once.
     */
    public function assess(Shipment $shipment): float
    {
        if (! BillingSettings::lateFeeEnabled()) {
            return 0.0;
        }

        return DB::transaction(function () use ($shipment): float {
            $locked = self::due()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if (! $locked || $locked->outstanding_balance <= 0 || self::hasPaymentInProgress($locked)) {
                return 0.0;
            }

            $percent = BillingSettings::lateFeePercent();
            $fee = self::feeFor($locked, $percent);

            if ($fee <= 0) {
                return 0.0;
            }

            $locked->forceFill([
                'late_fee' => $fee,
                'late_fee_percent' => $percent,
                'late_fee_assessed_at' => now(),
                'total' => round((float) $locked->total + $fee, 2),
            ])->auditAs('late_fee_charged', "Late payment fee of \${$fee} charged on shipment {$locked->shipping_reference}", [
                'percent' => $percent,
                'due_at' => $locked->payment_due_at->toDateString(),
            ], true)->save();

            $locked->recalculatePaymentStatus();

            return $fee;
        });
    }

    /**
     * Bring a charged fee down when a payment dated on or before the due date turns up, or when
     * the bill itself was reduced.
     */
    public function reassess(Shipment $shipment): void
    {
        DB::transaction(function () use ($shipment): void {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->first();

            if (! $locked || (float) $locked->late_fee <= 0) {
                return;
            }

            $current = (float) $locked->late_fee;
            $fee = min($current, self::feeFor($locked, (float) ($locked->late_fee_percent ?? BillingSettings::lateFeePercent())));

            if ($current - $fee < 0.005) {
                return;
            }

            $this->lowerTo($locked, $fee, 'late_fee_reduced', "Late payment fee on shipment {$locked->shipping_reference} reduced from \${$current} to \${$fee}");
        });
    }

    /**
     * Remove the fee for good. Also allowed before it is charged, when staff have agreed more time.
     */
    public function waive(Shipment $shipment, string $reason, ?User $by = null): void
    {
        DB::transaction(function () use ($shipment, $reason, $by): void {
            $locked = Shipment::query()->whereKey($shipment->getKey())->lockForUpdate()->firstOrFail();

            $locked->forceFill([
                'late_fee_waived_at' => now(),
                'late_fee_waived_by' => $by?->id,
                'late_fee_waived_reason' => $reason,
            ]);

            $this->lowerTo($locked, 0.0, 'late_fee_waived', "Late payment fee waived on shipment {$locked->shipping_reference}: {$reason}");
        });

        $shipment->refresh();
    }

    private function lowerTo(Shipment $shipment, float $fee, string $event, string $description): void
    {
        $shipment->total = max(round((float) $shipment->total - (float) $shipment->late_fee + $fee, 2), 0);
        $shipment->late_fee = $fee;

        // A fee removed because the money had arrived in time may be due again if that payment
        // is later deleted; a waived one never is (due() excludes it).
        if ($fee <= 0) {
            $shipment->late_fee_assessed_at = null;
            $shipment->late_fee_percent = null;
        }

        $shipment->auditAs($event, $description, highRisk: true)->save();
        $shipment->recalculatePaymentStatus();
    }

    /**
     * A checkout started recently whose result Paystack has not confirmed: the customer may
     * already have paid, so the fee waits for the next run.
     */
    private static function hasPaymentInProgress(Shipment $shipment): bool
    {
        return ShipmentPaymentAttempt::query()
            ->where('shipment_id', $shipment->id)
            ->where('status', ShipmentPaymentAttemptStatus::Pending->value)
            ->where('created_at', '>=', now()->subDay())
            ->exists();
    }
}
