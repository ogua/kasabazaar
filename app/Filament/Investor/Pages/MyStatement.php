<?php

namespace App\Filament\Investor\Pages;

use App\Enums\InvestmentCapitalType;
use App\Models\Investor;
use App\Service\InvestmentInterestService;
use App\Service\InvestmentStatementService;
use Filament\Actions\Action;
use Filament\Pages\Page;

class MyStatement extends Page
{
    protected static string $view = 'filament.investor.pages.my-statement';

    protected static ?string $navigationIcon = 'heroicon-o-document-text';

    protected static ?string $navigationLabel = 'Statement';

    protected static ?int $navigationSort = 3;

    protected static ?string $title = 'Account Statement';

    public function getInvestor(): Investor
    {
        return Investor::with([
            'investments.transactions',
            'investments.withdrawalRequests',
            'investments.interestPayouts' => fn ($query) => $query->whereIn('status', ['due', 'processing', 'paid', 'converted'])->orderBy('due_date'),
        ])
            ->findOrFail(auth()->user()->investor_id);
    }

    /**
     * Tranches the investor still holds. A tranche settled into a successor by a
     * capital conversion is excluded from every total on this page — the successor
     * carries the same capital, so counting both would double the figures. The
     * per-tranche history table below still lists them.
     */
    public function getLiveInvestments(): \Illuminate\Support\Collection
    {
        return $this->getInvestor()->investments->reject(fn ($investment) => $investment->isConverted());
    }

    public function getValuations(): array
    {
        $interestService = app(InvestmentInterestService::class);
        $investor = $this->getInvestor();
        $asOfDate = $investor->defaultAsOfDate();

        // A loan does not compound: its value is its outstanding principal, and the
        // interest it has earned is in its payouts, not in a projected accrual.
        return $investor->investments
            ->reject(fn ($investment) => $investment->isConverted())
            ->mapWithKeys(fn ($investment) => [$investment->id => $investment->capital_type === InvestmentCapitalType::loan
                ? [
                    'principal' => (float) $investment->principal_amount,
                    'interest_earned_total' => round((float) $investment->interestPayouts->sum('amount'), 2),
                    'compounded_balance' => (float) $investment->current_balance,
                    'as_of' => $asOfDate,
                ]
                : $interestService->valuationAsOf($investment, $asOfDate)])
            ->toArray();
    }

    public function getAsOfDate(): \Carbon\Carbon
    {
        return $this->getInvestor()->defaultAsOfDate();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('downloadStatement')
                ->label('Download Statement')
                ->icon('heroicon-o-document-arrow-down')
                ->color('danger')
                ->action('downloadPdf'),
        ];
    }

    public function downloadPdf()
    {
        $investor = $this->getInvestor();
        $pdf = InvestmentStatementService::generatePdf($investor);

        // Livewire only intercepts StreamedResponse/BinaryFileResponse as a browser
        // download; DomPDF's own ->download() returns a plain Response, which a
        // wire:click-triggered action silently swallows.
        \App\Services\Audit\Audit::download('My Statement (PDF)');

        return response()->streamDownload(function () use ($pdf) {
            echo $pdf->output();
        }, "investment-statement-{$investor->id}.pdf");
    }
}
