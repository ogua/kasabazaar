<x-filament-panels::page>
    @php
        $investor = $this->getInvestor();
        $valuations = $this->getValuations();
        $asOfDate = $this->getAsOfDate();
        $liveInvestments = $this->getLiveInvestments();
        $totalPrincipal = $liveInvestments->sum('principal_amount');
        $totalValue = collect($valuations)->sum('compounded_balance');
        $interestOwed = $liveInvestments->flatMap->interestPayouts
            ->filter(fn ($payout) => in_array($payout->status->value, ['due', 'processing'], true))
            ->sum(fn ($payout) => $payout->interestOutstanding());
        $payingInvestments = $liveInvestments->filter(
            fn ($investment) => $investment->capital_type === \App\Enums\InvestmentCapitalType::loan || $investment->interestPayouts->isNotEmpty()
        );
    @endphp

    <p class="mb-4 text-sm text-gray-500 dark:text-gray-400">
        Values below reflect posted ledger activity as of {{ $asOfDate->format('F j, Y') }} — matching your Investment
        Agreement. New interest accrues but only appears here once posted. A loan's value is its outstanding principal.
    </p>

    <div class="mb-6 grid grid-cols-1 gap-4 md:grid-cols-3">
        <div class="rounded-lg bg-white p-4 shadow dark:bg-gray-800">
            <div class="text-sm text-gray-500 dark:text-gray-400">Total Principal Invested</div>
            <div class="text-2xl font-bold text-gray-900 dark:text-gray-100">${{ number_format($totalPrincipal, 2) }}</div>
        </div>
        <div class="rounded-lg bg-white p-4 shadow dark:bg-gray-800">
            <div class="text-sm text-gray-500 dark:text-gray-400">Value as of {{ $asOfDate->format('M j, Y') }}</div>
            <div class="text-2xl font-bold text-gray-900 dark:text-gray-100">${{ number_format($totalValue, 2) }}</div>
        </div>
        <div class="rounded-lg bg-white p-4 shadow dark:bg-gray-800">
            <div class="text-sm text-gray-500 dark:text-gray-400">Interest Owed to You, Not Yet Paid</div>
            <div class="text-2xl font-bold text-gray-900 dark:text-gray-100">${{ number_format($interestOwed, 2) }}</div>
        </div>
    </div>

    <div class="rounded-lg bg-white shadow dark:bg-gray-800">
        <div class="border-b border-gray-200 p-4 dark:border-gray-700">
            <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Your Investments</h3>
        </div>
        <div class="overflow-x-auto p-4">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400">
                        <th class="pb-2">Reference</th>
                        <th class="pb-2">Type</th>
                        <th class="pb-2 text-right">Principal (USD)</th>
                        <th class="pb-2 text-right">Value as of {{ $asOfDate->format('M j, Y') }} (USD)</th>
                        <th class="pb-2">Status</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($investor->investments as $investment)
                        <tr class="border-t border-gray-200 dark:border-gray-700">
                            <td class="py-2 font-medium">{{ $investment->reference }}</td>
                            <td class="py-2">{{ $investment->capital_type->getLabel() }}</td>
                            <td class="py-2 text-right">${{ number_format($investment->principal_amount, 2) }}</td>
                            <td class="py-2 text-right">
                                @if (isset($valuations[$investment->id]))
                                    ${{ number_format($valuations[$investment->id]['compounded_balance'], 2) }}
                                @else
                                    <span class="text-gray-400">Carried into a new tranche</span>
                                @endif
                            </td>
                            <td class="py-2">{{ $investment->status->getLabel() }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>

    @foreach ($payingInvestments as $investment)
        <div class="mt-6 rounded-lg bg-white shadow dark:bg-gray-800">
            <div class="border-b border-gray-200 p-4 dark:border-gray-700">
                <h3 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Payments — {{ $investment->reference }}</h3>
                @if ($investment->repaysPrincipalInInstalments())
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        Original principal ${{ number_format($investment->principal_amount, 2) }} ·
                        repaid ${{ number_format($investment->interestPayouts->sum('principal_paid'), 2) }} ·
                        outstanding ${{ number_format($investment->current_balance, 2) }}
                    </p>
                @endif
            </div>
            <div class="overflow-x-auto p-4">
                @if ($investment->interestPayouts->isEmpty())
                    <p class="text-sm text-gray-500 dark:text-gray-400">No payments are due yet.</p>
                @else
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-gray-500 dark:text-gray-400">
                                <th class="pb-2">Period</th>
                                <th class="pb-2">Type</th>
                                <th class="pb-2">Due</th>
                                <th class="pb-2 text-right">Interest</th>
                                <th class="pb-2 text-right">Principal</th>
                                <th class="pb-2 text-right">Paid</th>
                                <th class="pb-2 text-right">Outstanding</th>
                                <th class="pb-2">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($investment->interestPayouts as $payout)
                                <tr class="border-t border-gray-200 dark:border-gray-700">
                                    <td class="py-2">{{ $payout->period_start->format('M j, Y') }} – {{ $payout->period_end->format('M j, Y') }}</td>
                                    <td class="py-2">{{ $payout->kind?->getLabel() }}</td>
                                    <td class="py-2">{{ $payout->kind === \App\Enums\InvestmentInterestPayoutKind::CarriedOver ? 'As funds allow' : $payout->due_date->format('M j, Y') }}</td>
                                    <td class="py-2 text-right">${{ number_format($payout->amount, 2) }}</td>
                                    <td class="py-2 text-right">{{ (float) $payout->principal_due > 0 ? '$'.number_format($payout->principal_due, 2) : '—' }}</td>
                                    <td class="py-2 text-right">${{ number_format((float) $payout->amount_paid + (float) $payout->principal_paid, 2) }}</td>
                                    <td class="py-2 text-right">${{ number_format($payout->totalOutstanding(), 2) }}</td>
                                    <td class="py-2">{{ $payout->statusLabel() }}{{ $payout->paid_at ? ' · '.$payout->paid_at->format('M j, Y') : '' }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        </div>
    @endforeach

    <p class="mt-4 text-xs text-gray-500 dark:text-gray-400">
        Click "Download Statement" above for a full professional statement including payment details, transaction
        history, and withdrawal requests for every investment you hold.
    </p>
</x-filament-panels::page>
