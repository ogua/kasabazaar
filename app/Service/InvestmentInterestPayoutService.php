<?php

namespace App\Service;

use App\Enums\InvestmentInterestPayoutKind;
use App\Enums\InvestmentInterestPayoutStatus;
use App\Enums\InvestmentStatus;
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

    public function generateDue(Investment $investment, Carbon $periodStart, Carbon $periodEnd, Carbon $dueDate, float $principalDue = 0.0): InvestmentInterestPayout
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
            'principal_due' => round($principalDue, 2),
            'kind' => InvestmentInterestPayoutKind::Scheduled->value,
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
                ->where('kind', InvestmentInterestPayoutKind::Scheduled->value)
                ->whereBetween('period_end', [
                    $period['due_date']->copy()->subDays(4)->toDateString(),
                    $period['due_date']->copy()->addDays(4)->toDateString(),
                ])
                ->exists();

            if (! $alreadyGenerated) {
                $created->push($this->generateDue($investment, $period['period_start'], $period['period_end'], $period['due_date'], $period['principal']));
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
     * A loan that repays principal in instalments repays principal_per_period with
     * each payment, and the final payment clears whatever is left. Interest stays a
     * flat share of the original principal_amount throughout, as the loan terms state.
     *
     * @return array<int, array{period_start: Carbon, period_end: Carbon, due_date: Carbon, rate: float, amount: float, principal: float, total: float, principal_after: float}>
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
        $instalment = $investment->repaysPrincipalInInstalments() ? (float) $investment->principal_per_period : 0.0;
        $principalLeft = (float) $investment->principal_amount;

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

            $principal = $instalment > 0
                ? round($isFinalPeriod ? $principalLeft : min($instalment, $principalLeft), 2)
                : 0.0;
            $principalLeft = round($principalLeft - $principal, 2);

            $schedule[] = [
                'period_start' => $periodStart,
                'period_end' => $dueDate->copy(),
                'due_date' => $dueDate->copy(),
                'rate' => $calc['rate'],
                'amount' => $calc['interest'],
                'principal' => $principal,
                'total' => round($calc['interest'] + $principal, 2),
                'principal_after' => $principalLeft,
            ];

            if ($isFinalPeriod) {
                break;
            }

            $period++;
        }

        return $schedule;
    }

    /**
     * Record an actual cash payment against a due/processing payout. A payment is
     * applied to the interest first, then to any loan principal instalment due with
     * it. Interest is a cash memo row (debit = credit) that never moves the balance;
     * principal is a principal_repayment row that reduces the loan's outstanding
     * balance. $paymentData['paid_on'] backdates the payment to when the money
     * actually left the company.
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

        $outstanding = $payout->totalOutstanding();
        $amount = round($amountOverride ?? $outstanding, 2);

        if ($amount <= 0 || $amount > $outstanding + 0.01) {
            throw new \InvalidArgumentException('The amount must be more than $0 and no more than the $'.number_format($outstanding, 2).' still owed on this payout.');
        }

        $paidOn = filled($paymentData['paid_on'] ?? null) ? Carbon::parse($paymentData['paid_on'])->startOfDay() : now();

        if ($paidOn->isAfter(now()->endOfDay())) {
            throw new \InvalidArgumentException('A payment cannot be dated in the future.');
        }

        return DB::transaction(function () use ($payout, $amount, $recordedBy, $paymentData, $paidOn) {
            $investment = $payout->investment;
            $interestPart = round(min($amount, $payout->interestOutstanding()), 2);
            $principalPart = round(min($amount - $interestPart, $payout->principalOutstanding()), 2);
            $periodLabel = "{$payout->period_start->format('M j, Y')} – {$payout->period_end->format('M j, Y')}";

            if ($interestPart > 0) {
                InvestmentTransaction::create([
                    'investment_id' => $investment->id,
                    'investor_id' => $investment->investor_id,
                    'date' => $paidOn,
                    'type' => InvestmentTransactionType::interest_payout->value,
                    'period_start' => $payout->period_start,
                    'period_end' => $payout->period_end,
                    'rate_applied' => $payout->rate_applied,
                    'op_balance' => $this->memoOpeningBalance($investment),
                    'debit' => $interestPart,
                    'credit' => $interestPart,
                    'posted' => true,
                    'posted_by' => $recordedBy->id,
                    'posted_at' => now(),
                    'reference_id' => $payout->id,
                    'description' => $payout->kind === InvestmentInterestPayoutKind::CarriedOver
                        ? "Payment towards interest carried over for {$periodLabel}"
                        : "Interest payout for period {$periodLabel}",
                ]);
            }

            if ($principalPart > 0) {
                $this->writePrincipalRow($investment, $payout, $principalPart, $paidOn, $recordedBy, "Principal repayment with the payment due {$payout->due_date->format('M j, Y')}");
            }

            $newAmountPaid = round((float) $payout->amount_paid + $interestPart, 2);
            $newPrincipalPaid = round((float) $payout->principal_paid + $principalPart, 2);
            $isFullyPaid = $newAmountPaid >= (float) $payout->amount - 0.01
                && $newPrincipalPaid >= (float) $payout->principal_due - 0.01;

            $payout->update([
                'amount_paid' => $newAmountPaid,
                'principal_paid' => $newPrincipalPaid,
                'paid_at' => $isFullyPaid ? $paidOn : $payout->paid_at,
                'status' => $isFullyPaid ? InvestmentInterestPayoutStatus::paid->value : InvestmentInterestPayoutStatus::processing->value,
                'payout_gateway' => $paymentData['payout_gateway'] ?? $payout->payout_gateway ?? 'manual',
                'payment_method' => $paymentData['payment_method'] ?? $payout->payment_method,
                'payment_reference' => $paymentData['payment_reference'] ?? $payout->payment_reference,
                'receipt_path' => $paymentData['receipt_path'] ?? $payout->receipt_path,
                'reviewed_by' => $recordedBy->id,
                'reviewed_at' => now(),
            ]);

            $this->closeLoanIfRepaid($investment->fresh());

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

            $this->restorePrincipal($payout, $staff, "Reversal of principal repaid with the payment due {$payout->due_date->format('M j, Y')}: {$reason}");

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

            $this->restorePrincipal($payout, $staff, "Correction: no principal actually repaid with the payment due {$payout->due_date->format('M j, Y')} — {$reason}");
            $payout->principal_paid = 0;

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
            'kind' => InvestmentInterestPayoutKind::PostedInterest->value,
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
     * Record interest the company owes from an earlier arrangement (for example an
     * investment's accrued interest when its capital became a loan) as a payout with
     * no schedule, paid in parts as funds allow through recordPayment(). It was
     * already expensed when it was credited, so it is not a new interest cost.
     */
    public function recordCarriedOverInterest(Investment $investment, float $amount, Carbon $periodStart, Carbon $periodEnd, User $staff, ?string $notes = null, ?Carbon $owedFrom = null): InvestmentInterestPayout
    {
        if ($amount <= 0) {
            throw new \InvalidArgumentException('The interest owed must be more than $0.');
        }

        if ($periodStart->greaterThan($periodEnd)) {
            throw new \InvalidArgumentException('The period start must not be after its end.');
        }

        return InvestmentInterestPayout::create([
            'investment_id' => $investment->id,
            'investor_id' => $investment->investor_id,
            'kind' => InvestmentInterestPayoutKind::CarriedOver->value,
            'period_start' => $periodStart->toDateString(),
            'period_end' => $periodEnd->toDateString(),
            'due_date' => ($owedFrom ?? now())->toDateString(),
            'principal_balance' => $investment->current_balance,
            // Earned under earlier terms, often at more than one rate: none applies here.
            'rate_applied' => 0,
            'amount' => round($amount, 2),
            'status' => InvestmentInterestPayoutStatus::due->value,
            'reviewed_by' => $staff->id,
            'reviewed_at' => now(),
            'notes' => trim('Interest carried over, payable as funds allow. '.($notes ?? '')),
        ]);
    }

    /**
     * The balance a cash-only memo row (debit = credit) records: the running balance,
     * which for a loan is its outstanding principal.
     */
    protected function memoOpeningBalance(Investment $investment): float
    {
        return (float) $investment->current_balance;
    }

    private function writePrincipalRow(Investment $investment, InvestmentInterestPayout $payout, float $amount, Carbon $date, User $by, string $description): void
    {
        $opening = (float) $investment->fresh()->current_balance;

        $row = InvestmentTransaction::create([
            'investment_id' => $investment->id,
            'investor_id' => $investment->investor_id,
            'date' => $date,
            'type' => InvestmentTransactionType::principal_repayment->value,
            'op_balance' => $opening,
            'debit' => $amount,
            'credit' => 0,
            'posted' => true,
            'posted_by' => $by->id,
            'posted_at' => now(),
            'reference_id' => $payout->id,
            'description' => $description,
        ]);

        $investment->update(['current_balance' => $row->cl_balance]);
    }

    /**
     * Undo the principal a payout repaid: a negative principal_repayment row puts it
     * back on the loan's outstanding balance (and reopens a loan closed by it).
     */
    private function restorePrincipal(InvestmentInterestPayout $payout, User $staff, string $description): void
    {
        $principalPaid = (float) $payout->principal_paid;

        if ($principalPaid <= 0) {
            return;
        }

        $investment = $payout->investment->fresh();
        $this->writePrincipalRow($investment, $payout, -$principalPaid, now(), $staff, $description);

        if ($investment->status === InvestmentStatus::closed) {
            $investment->update(['status' => InvestmentStatus::active->value]);
        }

        $payout->update(['principal_paid' => 0]);
    }

    /**
     * A loan repaid in instalments is finished once its principal is gone and nothing
     * is left unpaid on any payout.
     */
    private function closeLoanIfRepaid(Investment $investment): void
    {
        if (! $investment->repaysPrincipalInInstalments() || (float) $investment->current_balance > 0.005) {
            return;
        }

        $stillOwed = $investment->interestPayouts()
            ->whereIn('status', [InvestmentInterestPayoutStatus::due->value, InvestmentInterestPayoutStatus::processing->value])
            ->exists();

        if (! $stillOwed) {
            $investment->auditAs('repaid', "Loan {$investment->reference} fully repaid", [], true)
                ->update(['status' => InvestmentStatus::closed->value, 'next_payout_due_date' => null]);
        }
    }
}
