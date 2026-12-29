{{-- Shared loan clauses (Payment Terms / Prepayment / Default), used by both the
     single-tranche loan agreement and each loan section of the combined agreement so
     both documents always state identical terms for a loan tranche.
     Expects: $investment, $payoutSchedule, $loanRate --}}
@php
    $repaysInInstalments = $investment->repaysPrincipalInInstalments();
@endphp
<div class="section">
    <h2>Payment Terms</h2>
    @if ($repaysInInstalments)
        <p>
            Interest shall accrue at {{ number_format($loanRate, 2) }}% per annum, calculated as a flat rate on the
            original principal of ${{ number_format($investment->principal_amount, 2) }} for the full term of this loan,
            and shall not reduce as principal is repaid. The Company shall repay the principal in equal instalments of
            ${{ number_format($investment->principal_per_period, 2) }}, so that each payment combines interest and
            principal. Payments shall be made in cash to the Lender
            {{ $investment->payout_frequency ? strtolower($investment->payout_frequency->getLabel()) : 'as scheduled below' }},
            on the following schedule:
        </p>
        <table>
            <tr>
                <th>No.</th>
                <th>Due Date</th>
                <th>Interest (USD)</th>
                <th>Principal (USD)</th>
                <th>Payment (USD)</th>
                <th>Principal Outstanding After (USD)</th>
            </tr>
            @foreach ($payoutSchedule as $index => $row)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td>{{ $row['due_date']->format('M j, Y') }}</td>
                    <td>{{ number_format($row['amount'], 2) }}</td>
                    <td>{{ number_format($row['principal'], 2) }}</td>
                    <td>{{ number_format($row['total'], 2) }}</td>
                    <td>{{ number_format($row['principal_after'], 2) }}</td>
                </tr>
            @endforeach
            <tr>
                <td colspan="2"><strong>Total</strong></td>
                <td><strong>{{ number_format(collect($payoutSchedule)->sum('amount'), 2) }}</strong></td>
                <td><strong>{{ number_format(collect($payoutSchedule)->sum('principal'), 2) }}</strong></td>
                <td><strong>{{ number_format(collect($payoutSchedule)->sum('total'), 2) }}</strong></td>
                <td></td>
            </tr>
        </table>
        <p>
            The final payment, due on the Maturity Date of {{ $investment->maturity_date?->format('F j, Y') ?? '—' }},
            repays the last of the principal.
        </p>
    @else
        <p>
            Interest on the principal shall accrue at {{ number_format($loanRate, 2) }}% per annum, calculated
            on the outstanding principal balance, which shall remain unchanged throughout the term of this
            loan, and shall be paid in cash to the Lender {{ $investment->payout_frequency ? strtolower($investment->payout_frequency->getLabel()) : 'as scheduled below' }},
            on the following schedule:
        </p>
        <table>
            <tr>
                <th>Period</th>
                <th>Due Date</th>
                <th>Interest Amount (USD)</th>
            </tr>
            @foreach ($payoutSchedule as $row)
                <tr>
                    <td>{{ $row['period_start']->format('M j, Y') }} – {{ $row['period_end']->format('M j, Y') }}</td>
                    <td>{{ $row['due_date']->format('M j, Y') }}</td>
                    <td>{{ number_format($row['amount'], 2) }}</td>
                </tr>
            @endforeach
        </table>
        <p>
            The entire outstanding principal balance of ${{ number_format($investment->principal_amount, 2) }}
            shall be due and payable in full on the Maturity Date,
            {{ $investment->maturity_date?->format('F j, Y') ?? '—' }}.
        </p>
    @endif
</div>

@php
    $carriedOver = $investment->interestPayouts()
        ->where('kind', \App\Enums\InvestmentInterestPayoutKind::CarriedOver->value)
        ->whereIn('status', ['due', 'processing', 'paid'])
        ->orderBy('period_start')
        ->get();
@endphp
@if ($carriedOver->isNotEmpty())
    @php
        $carriedTotal = $carriedOver->sum('amount');
        $carriedPaid = $carriedOver->sum('amount_paid');
        $carriedOutstanding = $carriedOver->sum(fn ($payout) => $payout->interestOutstanding());
    @endphp
    <div class="section">
        <h2>Interest Carried Over</h2>
        <p>
            Interest of ${{ number_format($carriedTotal, 2) }} earned by the Lender before this loan, for the period
            {{ $carriedOver->min('period_start')->format('F j, Y') }} to {{ $carriedOver->max('period_end')->format('F j, Y') }},
            remains owed to the Lender separately from the payment schedule above. It does not form part of the
            principal, does not earn further interest, and shall be paid by the Company in one or more payments as
            funds allow.
        </p>
        <table>
            <tr>
                <th>Interest Owed (USD)</th>
                <th>Paid to Date (USD)</th>
                <th>Outstanding (USD)</th>
            </tr>
            <tr>
                <td>{{ number_format($carriedTotal, 2) }}</td>
                <td>{{ number_format($carriedPaid, 2) }}</td>
                <td>{{ number_format($carriedOutstanding, 2) }}</td>
            </tr>
        </table>
    </div>
@endif

<div class="section">
    <h2>Prepayment</h2>
    <p>{{ config('investment.legal.prepayment_clause') }}</p>
</div>

<div class="section">
    <h2>Default</h2>
    <p>{{ str_replace(':days', (string) config('investment.legal.default_notice_days'), config('investment.legal.default_clause')) }}</p>
</div>
