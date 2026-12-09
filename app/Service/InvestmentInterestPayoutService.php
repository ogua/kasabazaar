<?php

namespace App\Service;

use App\Enums\InvestmentCapitalType;
use App\Enums\InvestmentInterestPayoutStatus;
use App\Enums\InvestmentTransactionType;
use App\Models\Investment;
use App\Models\InvestmentInterestPayout;
use App\Models\InvestmentTransaction;
use App\Models\User;
use App\Notifications\InvestmentInterestPayoutStatusUpdated;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Handles cash interest payouts. A loan's payouts are scheduled here — simple
 * interest on the flat principal_amount that never folds into current_balance. An
 * investment set to pay its interest out gets one payout per posting instead: the
 * interest is credited by InvestmentInterestService, then moved off the balance into
 * a due payout by payOutPostedInterest().
 */
class InvestmentInterestPayoutService
{
    public function __construct(protected InvestmentRateResolver $rateResolver) {}

    /**
     * Simple interest for one payout period, computed off the flat principal_amount
     * (never current_balance — a loan's balance does not compound). The rate is
     * resolved once, from the investment's start year, and reused for every period
     * regardless of which calendar year it falls in: loans carry a fixed rate for
     * the life of the term, unlike compounding investments which may re-price
     * annually via company-wide rate settings.
     *
     * Interest is a flat share of the annual amount (principal × rate ÷ payments per
     * year) rather than day-counted — this matches how loan agreements are normally
     * written (e.g. a 9% quarterly loan pays exactly principal × 9% ÷ 4 every quarter)
     * even though the final period may span fewer days than a full period when clamped
     * to the maturity date.
     *
     * @return array{rate: float, source: string, days: int, interest: float}
     */
    public function periodInterest(Investment $investment, Carbon $periodStart, Carbon $periodEnd): array
    {
        $resolved = $this->rateResolver->resolve($investment, Carbon::parse($investment->start_date)->year);
        $days = $periodStart->diffInDays($periodEnd) + 1;
        $paymentsPerYear = 12 / $investment->payout_frequency->months();
        $interest = round((float) $investment->principal_amount * ($resolved['rate'] / 100) / $paymentsPerYear, 2);

        return [
            'rate' => $resolved['rate'],
            'source' => $resolved['source'],
            'days' => $days,
            'interest' => $interest,
        ];
    }

    public function generateDue(Investment $investment, Carbon $periodStart, Carbon $periodEnd, Carbon $dueDate): InvestmentInterestPayout
    {
        $calc = $this->periodInterest($investment, $periodStart, $periodEnd);

        return InvestmentInterestPayout::create([
            'investment_id' => $investment->id,
            'investor_id' => $investment->investor_id,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'due_date' => $dueDate->toDateString(),
            'principal_balance' => $investment->principal_amount,
            'rate_applied' => $calc['rate'],
            'amount' => $calc['interest'],
            'status' => InvestmentInterestPayoutStatus::due->value,
        ]);
    }

    /**
     * Create a due payout row for every scheduled period that has fallen due by $asOf
     * and has none yet, then point next_payout_due_date at the next unpaid period (null
     * once the final period is generated). Driven by projectSchedule(), so the rows
     * always match the agreement, and a run missed for any reason catches up every
     * period it skipped. A period counts as generated when a row (including a
     * discarded one) ends within a few days of its due date, which also recognises
     * rows created before due dates were anchored without month overflow.
     *
     * @return Collection<int, InvestmentInterestPayout>
     */
    public function generateDuePayouts(Investment $investment, Carbon $asOf): Collection
    {
        $created = collect();
        $nextDueDate = null;

        foreach ($this->projectSchedule($investment) as $period) {
            if ($period['due_date']->greaterThan($asOf)) {
                $nextDueDate = $period['due_date'];

                break;
            }

            $alreadyGenerated = InvestmentInterestPayout::withTrashed()
                ->where('investment_id', $investment->id)
                ->whereBetween('period_end', [
                    $period['due_date']->copy()->subDays(4)->toDateString(),
                    $period['due_date']->copy()->addDays(4)->toDateString(),
                ])
                ->exists();

            if (! $alreadyGenerated) {
                $created->push($this->generateDue($investment, $period['period_start'], $period['period_end'], $period['due_date']));
            }
        }

        $investment->update(['next_payout_due_date' => $nextDueDate]);

        return $created;
    }

    /**
     * Project the full payout schedule for a loan from start_date to maturity_date —
     * used both by the agreement PDF (so the schedule shown to the lender matches
     * exactly what will be generated) and available for staff preview. Read-only;
     * does not create any rows.
     *
     * @return array<int, array{period_start: Carbon, period_end: Carbon, due_date: Carbon, rate: float, amount: float}>
     */
    public function projectSchedule(Investment $investment): array
    {
        if (! $investment->payout_frequency || ! $investment->maturity_date) {
            return [];
        }

        $months = $investment->payout_frequency->months();
        $maturityDate = Carbon::parse($investment->maturity_date);
        $startDate = Carbon::parse($investment->start_date);
        $schedule = [];
        $period = 1;

        while (true) {
            // Every period is anchored directly to start_date (start_date + N months),
            // not chained off the previous period's end — so due dates always land on
            // the same day-of-month as the start date (e.g. the 15th of every quarter),
            // matching how a physical loan agreement is normally dated. Consecutive
            // periods share their boundary date (period 1 ends May 15, period 2 begins
            // May 15) rather than starting the day after, since interest is now a flat
            // per-period share rather than day-counted.
            // No-overflow, so a loan started on the 31st falls due on the last day of
            // shorter months (Feb 28) instead of spilling into the next (Mar 3).
            $periodStart = $startDate->copy()->addMonthsNoOverflow(($period - 1) * $months);
            $naturalDueDate = $startDate->copy()->addMonthsNoOverflow($period * $months);

            // Clamp the final period to the true maturity date rather than overshooting
            // it — this keeps the schedule aligned whether maturity_date lands exactly
            // on a period boundary (the common case) or was manually overridden to match
            // an already-signed physical agreement (e.g. "day before anniversary").
            $isFinalPeriod = $naturalDueDate->gte($maturityDate);
            $dueDate = $isFinalPeriod ? $maturityDate->copy() : $naturalDueDate;

            $calc = $this->periodInterest($investment, $periodStart, $dueDate);

            $schedule[] = [
                'period_start' => $periodStart,
                'period_end' => $dueDate->copy(),
                'due_date' => $dueDate->copy(),
                'rate' => $calc['rate'],
                'amount' => $calc['interest'],
            ];

            if ($isFinalPeriod) {
                break;
            }

            $period++;
        }

        return $schedule;
    }

    /**
     * Record an actual cash payment against a due/processing payout. Unlike
     * InvestmentWithdrawalApprovalService::recordPayment(), this never touches
     * investment.current_balance or next_payout_due_date — the balance stays flat
     * for the life of a loan, and the cursor already advanced when this row was
     * generated (see GenerateInvestmentInterestPayoutDrafts).
     */
    public function recordPayment(InvestmentInterestPayout $payout, ?float $amountOverride, User $recordedBy, array $paymentData = []): InvestmentInterestPayout
    {
        if (! in_array($payout->status, [InvestmentInterestPayoutStatus::due, InvestmentInterestPayoutStatus::processing], true)) {
            throw new \InvalidArgumentException("Only a due or processing payout can be paid; this one is {$payout->status->getLabel()}.");
        }

        // While a Paystack transfer is in flight only its own confirmation may record
        // it — a manual entry as well would pay the same money twice.
        if ($this->hasTransferInFlight($payout) && ($paymentData['payment_reference'] ?? null) !== $payout->paystack_transfer_code) {
            throw new \InvalidArgumentException('A Paystack transfer for this payout is still in progress. Wait for it to be confirmed or fail before recording a payment.');
        }

        $outstanding = round((float) $payout->amount - (float) $payout->amount_paid, 2);
        $amount = round($amountOverride ?? $outstanding, 2);

        if ($amount <= 0 || $amount > $outstanding + 0.01) {
            throw new \InvalidArgumentException('The amount must be more than $0 and no more than the $'.number_format($outstanding, 2).' still owed for this period.');
        }

        return DB::transaction(function () use ($payout, $amount, $recordedBy, $paymentData) {
            $investment = $payout->investment;

            // debit = credit so cl_balance collapses back to op_balance: cash leaves
            // the company but a loan's principal balance never moves for interest.
            InvestmentTransaction::create([
                'investment_id' => $investment->id,
                'investor_id' => $investment->investor_id,
                'date' => now(),
                'type' => InvestmentTransactionType::interest_payout->value,
                'period_start' => $payout->period_start,
                'period_end' => $payout->period_end,
                'rate_applied' => $payout->rate_applied,
                'op_balance' => $this->memoOpeningBalance($investment),
                'debit' => $amount,
                'credit' => $amount,
                'posted' => true,
                'posted_by' => $recordedBy->id,
                'posted_at' => now(),
                'reference_id' => $payout->id,
                'description' => "Interest payout for period {$payout->period_start->format('M j, Y')} – {$payout->period_end->format('M j, Y')}",
            ]);

            $newAmountPaid = round((float) $payout->amount_paid + $amount, 2);
            $isFullyPaid = $newAmountPaid >= (float) $payout->amount - 0.01;

            $payout->update([
                'amount_paid' => $newAmountPaid,
                'paid_at' => $isFullyPaid ? now() : $payout->paid_at,
                'status' => $isFullyPaid ? InvestmentInterestPayoutStatus::paid->value : InvestmentInterestPayoutStatus::processing->value,
                'payout_gateway' => $paymentData['payout_gateway'] ?? $payout->payout_gateway ?? 'manual',
                'payment_method' => $paymentData['payment_method'] ?? $payout->payment_method,
                'payment_reference' => $paymentData['payment_reference'] ?? $payout->payment_reference,
                'receipt_path' => $paymentData['receipt_path'] ?? $payout->receipt_path,
                'reviewed_by' => $recordedBy->id,
                'reviewed_at' => now(),
            ]);

            InvestorNotifier::notify($payout->investor_id, new InvestmentInterestPayoutStatusUpdated($payout->fresh()));

            return $payout->fresh();
        });
    }

    public function hasTransferInFlight(InvestmentInterestPayout $payout): bool
    {
        return $payout->status === InvestmentInterestPayoutStatus::processing
            && $payout->payout_gateway === 'paystack'
            && filled($payout->paystack_transfer_code);
    }

    public function markSkipped(InvestmentInterestPayout $payout, User $staff, string $reason): void
    {
        $payout->update([
            'status' => InvestmentInterestPayoutStatus::skipped->value,
            'notes' => trim(($payout->notes ?? '')."\nSkipped by {$staff->name} on ".now()->toDateTimeString().": {$reason}"),
            'reviewed_by' => $staff->id,
            'reviewed_at' => now(),
        ]);

        InvestorNotifier::notify($payout->investor_id, new InvestmentInterestPayoutStatusUpdated($payout->fresh()));
    }

    /**
     * Reverse a payout that already had cash movement (processing/paid) — records an
     * offsetting ledger entry rather than deleting the original, since real money may
     * already have left the company. Does not claw back funds already sent; that is
     * a manual banking matter staff must resolve separately.
     */
    public function reversePayout(InvestmentInterestPayout $payout, User $staff, string $reason): void
    {
        if (! in_array($payout->status, [InvestmentInterestPayoutStatus::processing, InvestmentInterestPayoutStatus::paid], true)) {
            throw new \InvalidArgumentException('Only a processing or paid payout can be reversed. Use "Discard" for a due payout instead.');
        }

        DB::transaction(function () use ($payout, $staff, $reason) {
            $investment = $payout->investment;
            $amount = (float) $payout->amount_paid;

            InvestmentTransaction::create([
                'investment_id' => $investment->id,
                'investor_id' => $investment->investor_id,
                'date' => now(),
                'type' => InvestmentTransactionType::interest_payout->value,
                'period_start' => $payout->period_start,
                'period_end' => $payout->period_end,
                'rate_applied' => $payout->rate_applied,
                'op_balance' => $this->memoOpeningBalance($investment),
                'debit' => -$amount,
                'credit' => -$amount,
                'posted' => true,
                'posted_by' => $staff->id,
                'posted_at' => now(),
                'reference_id' => $payout->id,
                'description' => "Reversal of interest payout for period {$payout->period_start->format('M j, Y')} – {$payout->period_end->format('M j, Y')}: {$reason}",
                'edited_by' => $staff->id,
                'edited_at' => now(),
            ]);

            $payout->update([
                'status' => InvestmentInterestPayoutStatus::reversed->value,
                'notes' => trim(($payout->notes ?? '')."\nReversed by {$staff->name} on ".now()->toDateTimeString().": {$reason}"),
                'reviewed_by' => $staff->id,
                'reviewed_at' => now(),
            ]);

            InvestorNotifier::notify($payout->investor_id, new InvestmentInterestPayoutStatusUpdated($payout->fresh()));
        });
    }

    /**
     * Correct a payout that was mistakenly marked paid/processing when no cash
     * actually moved — e.g. this loan only disburses interest at contract maturity,
     * with interest simply accruing (recorded as "due") each period until then.
     * Unlike reversePayout(), which assumes real money left the company and lands on
     * a permanent 'reversed' status, this cancels the phantom cash-movement entry and
     * puts the payout back to 'due' — still earned and owed, just not yet paid out —
     * so it behaves like any other due payout going forward (payable via
     * recordPayment() once the actual disbursement happens).
     */
    public function revertToDue(InvestmentInterestPayout $payout, User $staff, string $reason): InvestmentInterestPayout
    {
        if (! in_array($payout->status, [InvestmentInterestPayoutStatus::processing, InvestmentInterestPayoutStatus::paid], true)) {
            throw new \InvalidArgumentException('Only a processing or paid payout can be reverted to due.');
        }

        return DB::transaction(function () use ($payout, $staff, $reason) {
            $investment = $payout->investment;
            $amountPaid = (float) $payout->amount_paid;

            if ($amountPaid != 0.0) {
                InvestmentTransaction::create([
                    'investment_id' => $investment->id,
                    'investor_id' => $investment->investor_id,
                    'date' => now(),
                    'type' => InvestmentTransactionType::interest_payout->value,
                    'period_start' => $payout->period_start,
                    'period_end' => $payout->period_end,
                    'rate_applied' => $payout->rate_applied,
                    'op_balance' => $this->memoOpeningBalance($investment),
                    'debit' => -$amountPaid,
                    'credit' => -$amountPaid,
                    'posted' => true,
                    'posted_by' => $staff->id,
                    'posted_at' => now(),
                    'reference_id' => $payout->id,
                    'description' => "Correction: no cash actually paid for period {$payout->period_start->format('M j, Y')} – {$payout->period_end->format('M j, Y')} — {$reason}",
                    'edited_by' => $staff->id,
                    'edited_at' => now(),
                ]);
            }

            $payout->update([
                'status' => InvestmentInterestPayoutStatus::due->value,
                'amount_paid' => 0,
                'paid_at' => null,
                'payout_gateway' => null,
                'payment_method' => null,
                'payment_reference' => null,
                'receipt_path' => null,
                'notes' => trim(($payout->notes ?? '')."\nReverted to due by {$staff->name} on ".now()->toDateTimeString().": {$reason}"),
                'reviewed_by' => $staff->id,
                'reviewed_at' => now(),
            ]);

            InvestorNotifier::notify($payout->investor_id, new InvestmentInterestPayoutStatusUpdated($payout->fresh()));

            return $payout->fresh();
        });
    }

    /**
     * Move a just-posted interest credit off the balance of an investment that pays
     * its interest out, into a due payout staff can pay. Writes the interest_payout
     * ledger row (dated with the credit, so the next accrual starts from the balance
     * without it) and the payout that points back at the credit.
     */
    public function payOutPostedInterest(InvestmentTransaction $credit, float $balanceAfterCredit): InvestmentInterestPayout
    {
        $investment = $credit->investment;
        $amount = round((float) $credit->credit, 2);
        $creditDate = Carbon::parse($credit->date)->startOfDay();
        $periodLabel = $credit->period_start && $credit->period_end
            ? $credit->period_start->format('M j, Y').' – '.$credit->period_end->format('M j, Y')
            : (string) $credit->year;

        $payout = InvestmentInterestPayout::create([
            'investment_id' => $investment->id,
            'investor_id' => $investment->investor_id,
            'interest_transaction_id' => $credit->id,
            'period_start' => $credit->period_start?->toDateString() ?? Carbon::create($credit->year, 1, 1)->toDateString(),
            'period_end' => $credit->period_end?->toDateString() ?? $creditDate->toDateString(),
            'due_date' => $creditDate->max(now()->startOfDay())->toDateString(),
            'principal_balance' => $credit->op_balance,
            'rate_applied' => $credit->rate_applied,
            'amount' => $amount,
            'status' => InvestmentInterestPayoutStatus::due->value,
        ]);

        InvestmentTransaction::create([
            'investment_id' => $investment->id,
            'investor_id' => $investment->investor_id,
            'date' => $creditDate->toDateString(),
            'type' => InvestmentTransactionType::interest_payout->value,
            'period_start' => $credit->period_start,
            'period_end' => $credit->period_end,
            'rate_applied' => $credit->rate_applied,
            'op_balance' => $balanceAfterCredit,
            'debit' => $amount,
            'credit' => 0,
            'posted' => true,
            'posted_by' => $credit->posted_by,
            'posted_at' => now(),
            'reference_id' => $payout->id,
            'description' => "Interest for {$periodLabel} set aside for cash payout",
        ]);

        return $payout;
    }

    /**
     * Keep the payout of a pay-out posting in step when its interest credit is
     * revised or reversed: the set-aside ledger row always follows the credit, and a
     * still-due payout takes the new amount (or is skipped at zero). Interest that has
     * already been paid, or rolled into a conversion, cannot change underneath that
     * payment, so it is refused until the payout is reversed.
     */
    public function syncWithRevisedCredit(InvestmentInterestPayout $payout, float $newAmount, User $editor, ?string $reason = null): void
    {
        if (in_array($payout->status, [InvestmentInterestPayoutStatus::processing, InvestmentInterestPayoutStatus::paid, InvestmentInterestPayoutStatus::converted], true)) {
            throw new \RuntimeException(sprintf(
                'This interest has already been %s as a cash payout. Reverse that payout under Interest Payouts before changing the interest.',
                $payout->status === InvestmentInterestPayoutStatus::converted ? 'rolled into a conversion' : 'paid (or is being paid)'
            ));
        }

        $newAmount = round($newAmount, 2);

        InvestmentTransaction::where('reference_id', $payout->id)
            ->where('type', InvestmentTransactionType::interest_payout->value)
            ->where('debit', '>', 0)
            ->get()
            ->each(function (InvestmentTransaction $setAside) use ($newAmount) {
                $setAside->debit = $newAmount;
                $setAside->save();
            });

        if ($payout->status !== InvestmentInterestPayoutStatus::due) {
            return;
        }

        $note = sprintf('Amount changed from %s to %s by %s on %s%s', number_format((float) $payout->amount, 2), number_format($newAmount, 2), $editor->name, now()->toDateTimeString(), $reason ? ": {$reason}" : '');

        $payout->update(array_filter([
            'amount' => $newAmount,
            'status' => $newAmount <= 0 ? InvestmentInterestPayoutStatus::skipped->value : null,
            'notes' => trim(($payout->notes ?? '')."\n".$note),
            'reviewed_by' => $newAmount <= 0 ? $editor->id : null,
            'reviewed_at' => $newAmount <= 0 ? now() : null,
        ], fn ($value) => $value !== null));
    }

    /**
     * The balance a cash-only memo row (debit = credit) records: a loan's flat
     * principal, or an investment's running balance.
     */
    protected function memoOpeningBalance(Investment $investment): float
    {
        return $investment->capital_type === InvestmentCapitalType::loan
            ? (float) $investment->principal_amount
            : (float) $investment->current_balance;
    }
}
