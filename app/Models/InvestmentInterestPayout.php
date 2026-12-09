<?php

namespace App\Models;

use App\Enums\InvestmentInterestPayoutKind;
use App\Enums\InvestmentInterestPayoutStatus;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class InvestmentInterestPayout extends Model
{
    use Auditable, HasUuids, SoftDeletes;

    protected static string $auditLog = 'investors';

    /** @var list<string> */
    protected static array $auditHighRisk = ['amount', 'status'];

    protected $guarded = ['id'];

    protected $casts = [
        'period_start' => 'date',
        'period_end' => 'date',
        'due_date' => 'date',
        'paid_at' => 'date',
        'reviewed_at' => 'datetime',
        'status' => InvestmentInterestPayoutStatus::class,
        'kind' => InvestmentInterestPayoutKind::class,
        'principal_due' => 'decimal:2',
        'principal_paid' => 'decimal:2',
        'principal_balance' => 'decimal:2',
        'rate_applied' => 'decimal:2',
        'amount' => 'decimal:2',
        'amount_paid' => 'decimal:2',
    ];

    public function interestOutstanding(): float
    {
        return max(round((float) $this->amount - (float) $this->amount_paid, 2), 0.0);
    }

    public function principalOutstanding(): float
    {
        return max(round((float) $this->principal_due - (float) $this->principal_paid, 2), 0.0);
    }

    /**
     * Everything still owed on this payout: unpaid interest plus any loan principal
     * instalment due with it.
     */
    public function totalOutstanding(): float
    {
        return round($this->interestOutstanding() + $this->principalOutstanding(), 2);
    }

    /**
     * The status as the investor should read it: a payout paid in parts by hand is
     * "Partly paid", not "Processing" (which means a transfer is on its way).
     */
    public function statusLabel(): string
    {
        if ($this->status === InvestmentInterestPayoutStatus::processing
            && blank($this->paystack_transfer_code)
            && ((float) $this->amount_paid + (float) $this->principal_paid) > 0) {
            return 'Partly paid';
        }

        return (string) $this->status->getLabel();
    }

    public function totalDue(): float
    {
        return round((float) $this->amount + (float) $this->principal_due, 2);
    }

    public function investment(): BelongsTo
    {
        return $this->belongsTo(Investment::class);
    }

    public function investor(): BelongsTo
    {
        return $this->belongsTo(Investor::class);
    }

    /**
     * The posted interest credit this payout pays out, for an investment that pays
     * its interest in cash. Null for a loan's scheduled payouts.
     */
    public function interestTransaction(): BelongsTo
    {
        return $this->belongsTo(InvestmentTransaction::class, 'interest_transaction_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    /**
     * @return array{0: class-string, 1: mixed}|null
     */
    public function auditScope(): ?array
    {
        return [Investment::class, $this->investment_id];
    }
}
