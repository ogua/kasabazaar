<?php

namespace Tests\Feature;

use App\Enums\InvestmentInterestPayoutStatus;
use App\Enums\InvestmentTransactionType;
use App\Models\Investment;
use App\Models\InvestmentInterestPayout;
use App\Models\InvestmentRateSetting;
use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\User;
use App\Service\InvestmentInterestPayoutService;
use App\Service\InvestmentInterestService;
use App\Service\InvestorPortfolioSummaryService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * An investment can pay its interest out in cash instead of compounding it, and
 * interest can never be posted for days that have not happened yet.
 */
class InvestmentInterestPayOutTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->staff = User::first() ?? User::factory()->create();

        InvestmentRateSetting::create(['year' => 2025, 'annual_rate' => 10]);
        InvestmentRateSetting::create(['year' => 2026, 'annual_rate' => 10]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function makeInvestment(string $handling, array $overrides = []): Investment
    {
        $investor = Investor::create(['name' => 'Pay Out Investor', 'status' => 'active']);

        return Investment::create(array_merge([
            'investor_id' => $investor->id,
            'principal_amount' => 10000,
            'start_date' => '2025-01-01',
            'contract_term_months' => 60,
            'status' => 'active',
            'interest_handling' => $handling,
        ], $overrides))->fresh();
    }

    private function postYear(Investment $investment, int $year): InvestmentTransaction
    {
        $service = app(InvestmentInterestService::class);

        return $service->postDraft($service->generateDraft($investment->fresh(), $year), $this->staff);
    }

    public function test_pay_out_posting_moves_the_interest_into_a_due_payout_and_keeps_the_balance_at_principal(): void
    {
        $investment = $this->makeInvestment('payout');

        $credit = $this->postYear($investment, 2025);

        $this->assertEquals(1000.00, (float) $credit->credit);
        $this->assertEquals(10000.00, (float) $investment->fresh()->current_balance);

        $payout = InvestmentInterestPayout::where('investment_id', $investment->id)->sole();
        $this->assertSame(InvestmentInterestPayoutStatus::due, $payout->status);
        $this->assertEquals(1000.00, (float) $payout->amount);
        $this->assertSame($credit->id, $payout->interest_transaction_id);
        $this->assertSame('2025-12-31', $payout->period_end->toDateString());
        $this->assertSame('2026-12-09', $payout->due_date->toDateString());

        $setAside = InvestmentTransaction::where('reference_id', $payout->id)->sole();
        $this->assertSame(InvestmentTransactionType::interest_payout, $setAside->type);
        $this->assertEquals(1000.00, (float) $setAside->debit);
        $this->assertEquals(10000.00, (float) $setAside->cl_balance);
    }

    public function test_the_next_years_interest_is_earned_on_the_principal_only(): void
    {
        $investment = $this->makeInvestment('payout', ['start_date' => '2024-01-01']);
        InvestmentRateSetting::create(['year' => 2024, 'annual_rate' => 10]);

        $this->postYear($investment, 2024);
        $credit2025 = $this->postYear($investment, 2025);

        $this->assertEquals(1000.00, (float) $credit2025->credit);
        $this->assertEquals(10000.00, (float) $investment->fresh()->current_balance);
        $this->assertSame(2, InvestmentInterestPayout::where('investment_id', $investment->id)->count());
    }

    public function test_a_compounding_investment_creates_no_payout(): void
    {
        $investment = $this->makeInvestment('compound');

        $this->postYear($investment, 2025);

        $this->assertEquals(11000.00, (float) $investment->fresh()->current_balance);
        $this->assertSame(0, InvestmentInterestPayout::where('investment_id', $investment->id)->count());
    }

    public function test_paying_the_payout_leaves_the_balance_unchanged(): void
    {
        $investment = $this->makeInvestment('payout');
        $this->postYear($investment, 2025);
        $payout = InvestmentInterestPayout::where('investment_id', $investment->id)->sole();

        $paid = app(InvestmentInterestPayoutService::class)->recordPayment($payout, null, $this->staff, ['payment_method' => 'bank_transfer']);

        $this->assertSame(InvestmentInterestPayoutStatus::paid, $paid->status);
        $this->assertEquals(10000.00, (float) $investment->fresh()->current_balance);

        $memo = InvestmentTransaction::where('reference_id', $payout->id)->where('credit', '>', 0)->sole();
        $this->assertEquals(10000.00, (float) $memo->op_balance);
        $this->assertEquals(10000.00, (float) $memo->cl_balance);
    }

    public function test_revising_the_interest_updates_a_due_payout_and_keeps_the_balance_at_principal(): void
    {
        $investment = $this->makeInvestment('payout');
        $credit = $this->postYear($investment, 2025);

        app(InvestmentInterestService::class)->reviseInterestTransaction($credit, 800, $this->staff, 'Rate agreed at 8%');

        $payout = InvestmentInterestPayout::where('investment_id', $investment->id)->sole();
        $this->assertEquals(800.00, (float) $payout->amount);
        $this->assertSame(InvestmentInterestPayoutStatus::due, $payout->status);
        $this->assertEquals(800.00, (float) InvestmentTransaction::where('reference_id', $payout->id)->sole()->debit);
        $this->assertEquals(10000.00, (float) $investment->fresh()->current_balance);
    }

    public function test_reversing_the_interest_skips_its_due_payout(): void
    {
        $investment = $this->makeInvestment('payout');
        $credit = $this->postYear($investment, 2025);

        app(InvestmentInterestService::class)->reverseInterestCredit($credit, $this->staff, 'Posted in error');

        $payout = InvestmentInterestPayout::where('investment_id', $investment->id)->sole();
        $this->assertSame(InvestmentInterestPayoutStatus::skipped, $payout->status);
        $this->assertEquals(10000.00, (float) $investment->fresh()->current_balance);
    }

    public function test_interest_that_was_already_paid_out_cannot_be_revised(): void
    {
        $investment = $this->makeInvestment('payout');
        $credit = $this->postYear($investment, 2025);
        $payout = InvestmentInterestPayout::where('investment_id', $investment->id)->sole();
        app(InvestmentInterestPayoutService::class)->recordPayment($payout, null, $this->staff);

        try {
            app(InvestmentInterestService::class)->reviseInterestTransaction($credit->fresh(), 500, $this->staff);
            $this->fail('Revising paid-out interest should be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Reverse that payout', $e->getMessage());
        }

        $this->assertEquals(1000.00, (float) $credit->fresh()->credit);
        $this->assertEquals(1000.00, (float) $payout->fresh()->amount);
    }

    public function test_portfolio_summary_counts_pay_out_interest_as_earned_and_owed(): void
    {
        $investment = $this->makeInvestment('payout');
        $this->postYear($investment, 2025);

        $summary = app(InvestorPortfolioSummaryService::class)->compute($investment->investor_id);

        $this->assertEquals(10000.00, $summary['total_principal']);
        $this->assertEquals(1000.00, $summary['total_interest_earned']);
        $this->assertEquals(11000.00, $summary['current_portfolio_value']);
    }

    public function test_interest_for_days_not_yet_earned_cannot_be_posted(): void
    {
        $investment = $this->makeInvestment('compound', ['start_date' => '2026-06-01']);
        $service = app(InvestmentInterestService::class);
        $draft = $service->generateManualDraft($investment, Carbon::parse('2026-06-01'), Carbon::parse('2026-12-31'), 17.5);

        try {
            $service->postDraft($draft, $this->staff);
            $this->fail('Posting interest through a future date should be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('not been earned yet', $e->getMessage());
        }

        $this->assertFalse((bool) $draft->fresh()->posted);
        $this->assertEquals(10000.00, (float) $investment->fresh()->current_balance);
    }

    public function test_interest_through_today_can_be_posted(): void
    {
        $investment = $this->makeInvestment('compound', ['start_date' => '2026-06-01']);
        $service = app(InvestmentInterestService::class);
        $draft = $service->generateManualDraft($investment, Carbon::parse('2026-06-01'), Carbon::parse('2026-12-09'), 17.5);

        $posted = $service->postDraft($draft, $this->staff);

        $this->assertTrue((bool) $posted->posted);
        $this->assertGreaterThan(10000, (float) $investment->fresh()->current_balance);
    }
}
