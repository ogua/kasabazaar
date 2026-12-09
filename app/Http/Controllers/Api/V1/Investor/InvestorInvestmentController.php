<?php

namespace App\Http\Controllers\Api\V1\Investor;

use App\Enums\InvestmentCapitalType;
use App\Http\Resources\InvestmentResource;
use App\Http\Resources\InvestmentTransactionResource;
use App\Models\Investment;
use App\Models\InvestmentInterestPayout;
use App\Service\InvestmentInterestService;
use App\Service\InvestmentPaymentService;
use App\Service\InvestorPortfolioSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InvestorInvestmentController extends InvestorBaseController
{
    /**
     * Everything InvestmentResource reads. The two conversion relations are what
     * populate converted_from_reference / converted_to_reference — without them the
     * resource's whenLoaded() guards omit the fields entirely rather than lazy-loading
     * one query per tranche.
     */
    private const RESOURCE_RELATIONS = [
        'interestPayouts',
        'convertedFromConversion',
        'conversionSources.conversion.targetInvestment',
    ];

    public function index(): JsonResponse
    {
        // Converted tranches are excluded: the successor tranche holds the same
        // capital, so listing both would show the investor their money twice.
        // A converted tranche remains reachable via show() and on the statement PDF,
        // which are history documents rather than a position list.
        $investments = Investment::where('investor_id', $this->investorId())
            ->excludingConverted()
            ->with(self::RESOURCE_RELATIONS)
            ->orderByDesc('start_date')
            ->get();

        return $this->success(InvestmentResource::collection($investments));
    }

    /**
     * Same figures shown first on the investor Filament panel's dashboard —
     * both call InvestorPortfolioSummaryService so the two never drift apart.
     */
    public function portfolioSummary(InvestorPortfolioSummaryService $service): JsonResponse
    {
        $facts = $service->facts($this->investorId());

        return $this->success([
            ...$service->compute($this->investorId()),
            ...collect($facts)->except('holdings')->all(),
            // The rules a withdrawal request is checked against, so the app can explain them up front.
            'withdrawal_rules' => [
                'partial_minimum' => (float) config('investment.partial_minimum'),
                'minimum_remaining_balance' => (float) config('investment.minimum_remaining_balance'),
            ],
            'holdings' => $facts['holdings']->map(fn (Investment $investment) => [
                'id' => $investment->id,
                'reference' => $investment->reference,
                'capital_type' => $investment->capital_type->value,
                'capital_type_label' => $investment->capital_type->getLabel(),
                'principal_amount' => (float) $investment->principal_amount,
                'current_balance' => (float) $investment->current_balance,
                'maturity_date' => $investment->maturity_date?->toDateString(),
                'status' => $investment->status->value,
                'status_label' => $investment->status->getLabel(),
            ])->values(),
        ]);
    }

    /**
     * A loan tranche's interest payout schedule (all of the investor's loans, or one).
     */
    public function interestPayouts(Request $request): JsonResponse
    {
        $payouts = InvestmentInterestPayout::where('investor_id', $this->investorId())
            ->when($request->input('investment_id'), fn ($query, $id) => $query->where('investment_id', $id))
            ->with('investment:id,reference')
            ->orderByDesc('due_date')
            ->paginate((int) $request->input('per_page', 30));

        return $this->paginated($payouts, fn (InvestmentInterestPayout $payout) => [
            'id' => $payout->id,
            'investment_id' => $payout->investment_id,
            'investment_reference' => $payout->investment?->reference,
            'period_start' => $payout->period_start?->toDateString(),
            'period_end' => $payout->period_end?->toDateString(),
            'due_date' => $payout->due_date?->toDateString(),
            'rate_applied' => (float) $payout->rate_applied,
            'amount' => (float) $payout->amount,
            'amount_paid' => (float) $payout->amount_paid,
            'kind' => $payout->kind?->value,
            'kind_label' => $payout->kind?->getLabel(),
            'principal_due' => (float) $payout->principal_due,
            'principal_paid' => (float) $payout->principal_paid,
            'total_due' => $payout->totalDue(),
            'outstanding' => $payout->totalOutstanding(),
            'status' => $payout->status->value,
            'status_label' => $payout->status->getLabel(),
            'paid_at' => $payout->paid_at?->toDateString(),
        ]);
    }

    public function show(string $id): JsonResponse
    {
        $investment = Investment::where('investor_id', $this->investorId())
            ->with(self::RESOURCE_RELATIONS)
            ->findOrFail($id);

        // A loan's balance never compounds — interest lives entirely in
        // interestPayouts, not the compounding investment-tranche formula, which
        // would misrepresent it (and always read $0 interest, since loan interest
        // never creates an interest_credit transaction). Same distinction already
        // applied to the admin UI, investor panel, and account statement PDF.
        if ($investment->capital_type === InvestmentCapitalType::loan) {
            // Collection::whereIn() loosely compares against the raw strings, which
            // never matches the enum-cast `status` — filter on ->value instead.
            $payouts = $investment->interestPayouts->filter(fn ($p) => in_array($p->status->value, ['due', 'processing', 'paid'], true));
            $unpaidPayouts = $payouts->filter(fn ($p) => in_array($p->status->value, ['due', 'processing'], true));

            $valuation = [
                'capital_type' => 'loan',
                'principal' => (float) $investment->principal_amount,
                'interest_earned_total' => null,
                'compounded_balance' => null,
                'interest_accrued_total' => round((float) $payouts->sum('amount'), 2),
                'interest_paid_total' => round((float) $payouts->sum('amount_paid'), 2),
                'interest_owed' => round((float) $unpaidPayouts->sum(fn ($p) => (float) $p->amount - (float) $p->amount_paid), 2),
                'principal_repaid' => round((float) $payouts->sum('principal_paid'), 2),
                'principal_outstanding' => (float) $investment->current_balance,
                'as_of' => now()->toDateString(),
            ];
        } else {
            // Pinned to the last actually-posted period, not now() — otherwise
            // valuationAsOf() projects an extra, not-yet-posted partial-year accrual
            // on top of the posted balance whenever last_interest_posted_year trails
            // the current year, showing the investor a return they haven't been
            // credited. Same defaultAsOfDate() already used by the agreement PDF
            // and account statement, so the figure is identical everywhere it's shown.
            $result = app(InvestmentInterestService::class)->valuationAsOf($investment, $investment->defaultAsOfDate());

            // An investment set to pay out has its posted interest in payout rows too.
            $payouts = $investment->interestPayouts->filter(fn ($p) => in_array($p->status->value, ['due', 'processing', 'paid'], true));
            $tracksPayouts = $investment->paysInterestOut() || $payouts->isNotEmpty();

            $valuation = [
                'capital_type' => 'investment',
                'principal' => $result['principal'],
                'interest_earned_total' => $result['interest_earned_total'],
                'compounded_balance' => $result['compounded_balance'],
                'interest_accrued_total' => $tracksPayouts ? round((float) $payouts->sum('amount'), 2) : null,
                'interest_paid_total' => $tracksPayouts ? round((float) $payouts->sum('amount_paid'), 2) : null,
                'interest_owed' => $tracksPayouts
                    ? round((float) $payouts->sum(fn ($p) => (float) $p->amount - (float) $p->amount_paid), 2)
                    : null,
                'as_of' => $result['as_of']->toDateString(),
            ];
        }

        return $this->success([
            'investment' => new InvestmentResource($investment),
            'valuation' => $valuation,
        ]);
    }

    public function transactions(string $id): JsonResponse
    {
        $investment = Investment::where('investor_id', $this->investorId())->findOrFail($id);

        $transactions = $investment->transactions()
            ->where('posted', true)
            ->orderByDesc('date')
            ->get();

        return $this->success(InvestmentTransactionResource::collection($transactions));
    }

    /**
     * Investor self-serve "Invest Now": creates a pending_payment tranche and
     * initiates a hosted checkout. The mobile app opens the returned url in an
     * in-app browser, then calls verify() once the browser closes.
     */
    public function store(Request $request, InvestmentPaymentService $service): JsonResponse
    {
        $data = $request->validate([
            'principal_amount' => 'required|numeric|min:0.01',
            'gateway' => 'required|in:paystack,stripe',
        ]);

        $investor = $this->investor();

        $investment = Investment::create([
            'investor_id' => $investor->id,
            'principal_amount' => $data['principal_amount'],
            'start_date' => now(),
            'deposit_gateway' => $data['gateway'],
            'recorded_by' => auth()->id(),
        ]);

        $email = $investor->email ?? auth()->user()->email;

        try {
            $result = $data['gateway'] === 'stripe'
                ? $service->initiateStripe($investment, $email, config('app.url'), config('app.url'))
                : $service->initiatePaystack($investment, $email);
        } catch (\Throwable $e) {
            $investment->delete();

            return $this->error($e->getMessage(), 422);
        }

        return $this->success([
            'investment_id' => $investment->id,
            'gateway' => $result['gateway'],
            'url' => $result['url'],
            'reference' => $result['reference'],
        ], 'Checkout initiated.', 201);
    }

    /**
     * Called by the client once its in-app browser closes, to confirm payment
     * immediately rather than waiting on the webhook (which still runs as the
     * authoritative, idempotent backstop).
     */
    public function verify(Request $request, string $id, InvestmentPaymentService $service): JsonResponse
    {
        $data = $request->validate(['reference' => 'required|string']);

        $investment = Investment::where('investor_id', $this->investorId())->findOrFail($id);

        try {
            $verified = $investment->deposit_gateway === 'stripe'
                ? $service->verifyAndRecordStripe($data['reference'])
                : $service->verifyAndRecordPaystack($data['reference']);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        if ($verified->id !== $investment->id) {
            return $this->error('Reference does not match this investment.', 422);
        }

        return $this->success(new InvestmentResource($verified), 'Payment confirmed.');
    }
}
