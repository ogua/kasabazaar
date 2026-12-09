<?php

namespace Tests\Feature;

use App\Enums\InvestmentInterestPayoutKind;
use App\Enums\InvestmentInterestPayoutStatus;
use App\Enums\InvestmentStatus;
use App\Enums\InvestmentTransactionType;
use App\Models\Investment;
use App\Models\InvestmentInterestPayout;
use App\Models\InvestmentRateOverride;
use App\Models\InvestmentTransaction;
use App\Models\Investor;
use App\Models\User;
use App\Service\InvestmentAgreementService;
use App\Service\InvestmentInterestPayoutService;
use App\Service\InvestmentStatementService;
use App\Service\InvestorPortfolioSummaryService;
use App\Services\InvestmentWithdrawalApprovalService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A loan that repays principal each quarter with flat interest on the original
 * principal, and interest carried over from an earlier arrangement that is paid
 * as funds allow. Figures follow a real loan: $40,000 at 11% over 5 years, $2,000
 * principal + $1,100 interest a quarter.
 */
class InvestmentLoanInstalmentTest extends TestCase
{
    use DatabaseTransactions;

    private User $staff;

    private InvestmentInterestPayoutService $payouts;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-09 10:00:00');
        $this->staff = User::first() ?? User::factory()->create();
        $this->payouts = app(InvestmentInterestPayoutService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function makeLoan(?float $principalPerPeriod = 2000): Investment
    {
        $investor = Investor::create(['name' => 'Instalment Lender', 'status' => 'active']);

        $loan = Investment::create([
            'investor_id' => $investor->id,
            'capital_type' => 'loan',
            'principal_amount' => 40000,
            'start_date' => '2026-08-01',
            'contract_term_months' => 60,
            'payout_frequency' => 'quarterly',
            'principal_per_period' => $principalPerPeriod,
            'status' => 'active',
        ]);
        InvestmentRateOverride::create(['investment_id' => $loan->id, 'year' => 2026, 'annual_rate' => 11]);

        return $loan->fresh();
    }

    private function firstPayout(Investment $loan): InvestmentInterestPayout
    {
        $this->payouts->generateDuePayouts($loan, now()->startOfDay());

        return InvestmentInterestPayout::where('investment_id', $loan->id)->orderBy('due_date')->firstOrFail();
    }

    public function test_schedule_has_twenty_payments_of_interest_plus_principal(): void
    {
        $schedule = $this->payouts->projectSchedule($this->makeLoan());

        $this->assertCount(20, $schedule);
        $this->assertSame('2026-11-01', $schedule[0]['due_date']->toDateString());
        $this->assertSame('2027-02-01', $schedule[1]['due_date']->toDateString());
        $this->assertSame('2031-08-01', $schedule[19]['due_date']->toDateString());

        foreach ($schedule as $row) {
            $this->assertEquals(1100.00, $row['amount']);
            $this->assertEquals(2000.00, $row['principal']);
            $this->assertEquals(3100.00, $row['total']);
        }

        $this->assertEquals(38000.00, $schedule[0]['principal_after']);
        $this->assertEquals(0.00, $schedule[19]['principal_after']);
        $this->assertEquals(22000.00, collect($schedule)->sum('amount'));
        $this->assertEquals(62000.00, collect($schedule)->sum('total'));
    }

    public function test_a_loan_without_instalments_keeps_its_principal_until_maturity(): void
    {
        $schedule = $this->payouts->projectSchedule($this->makeLoan(null));

        $this->assertEquals(0.00, collect($schedule)->sum('principal'));
        $this->assertEquals(40000.00, $schedule[19]['principal_after']);
    }

    public function test_due_payouts_carry_the_principal_instalment(): void
    {
        $loan = $this->makeLoan();
        $payout = $this->firstPayout($loan);

        $this->assertSame(1, InvestmentInterestPayout::where('investment_id', $loan->id)->count());
        $this->assertSame(InvestmentInterestPayoutKind::Scheduled, $payout->kind);
        $this->assertEquals(1100.00, (float) $payout->amount);
        $this->assertEquals(2000.00, (float) $payout->principal_due);
        $this->assertEquals(3100.00, $payout->totalOutstanding());
        $this->assertSame('2027-02-01', $loan->fresh()->next_payout_due_date->toDateString());
    }

    public function test_paying_the_quarter_repays_interest_and_principal_on_the_date_paid(): void
    {
        $loan = $this->makeLoan();
        $payout = $this->firstPayout($loan);

        $paid = $this->payouts->recordPayment($payout, 3100, $this->staff, [
            'paid_on' => '2026-11-01',
            'payment_method' => 'bank_transfer',
        ]);

        $this->assertSame(InvestmentInterestPayoutStatus::paid, $paid->status);
        $this->assertEquals(1100.00, (float) $paid->amount_paid);
        $this->assertEquals(2000.00, (float) $paid->principal_paid);
        $this->assertSame('2026-11-01', $paid->paid_at->toDateString());
        $this->assertEquals(38000.00, (float) $loan->fresh()->current_balance);

        $principalRow = InvestmentTransaction::where('investment_id', $loan->id)
            ->where('type', InvestmentTransactionType::principal_repayment->value)
            ->sole();
        $this->assertSame('2026-11-01', $principalRow->date->toDateString());
        $this->assertEquals(40000.00, (float) $principalRow->op_balance);
        $this->assertEquals(38000.00, (float) $principalRow->cl_balance);
    }

    public function test_a_part_payment_goes_to_interest_first(): void
    {
        $loan = $this->makeLoan();
        $payout = $this->firstPayout($loan);

        $partly = $this->payouts->recordPayment($payout, 1500, $this->staff);

        $this->assertSame(InvestmentInterestPayoutStatus::processing, $partly->status);
        $this->assertEquals(1100.00, (float) $partly->amount_paid);
        $this->assertEquals(400.00, (float) $partly->principal_paid);
        $this->assertEquals(39600.00, (float) $loan->fresh()->current_balance);

        $done = $this->payouts->recordPayment($partly, null, $this->staff);

        $this->assertSame(InvestmentInterestPayoutStatus::paid, $done->status);
        $this->assertEquals(38000.00, (float) $loan->fresh()->current_balance);
    }

    public function test_reverting_a_payment_puts_the_principal_back(): void
    {
        $loan = $this->makeLoan();
        $payout = $this->firstPayout($loan);
        $paid = $this->payouts->recordPayment($payout, null, $this->staff);

        $reverted = $this->payouts->revertToDue($paid, $this->staff, 'Recorded against the wrong loan');

        $this->assertSame(InvestmentInterestPayoutStatus::due, $reverted->status);
        $this->assertEquals(0.00, (float) $reverted->principal_paid);
        $this->assertEquals(40000.00, (float) $loan->fresh()->current_balance);
    }

    public function test_the_last_payment_clears_the_loan_and_closes_it(): void
    {
        $loan = $this->makeLoan();
        Carbon::setTestNow('2031-08-02 09:00:00');

        $this->payouts->generateDuePayouts($loan, now()->startOfDay());
        $all = InvestmentInterestPayout::where('investment_id', $loan->id)->orderBy('due_date')->get();
        $this->assertCount(20, $all);

        foreach ($all as $payout) {
            $this->payouts->recordPayment($payout, null, $this->staff);
        }

        $loan->refresh();
        $this->assertEquals(0.00, (float) $loan->current_balance);
        $this->assertSame(InvestmentStatus::closed, $loan->status);
        $this->assertNull(app(InvestmentWithdrawalApprovalService::class)->requestLoanPrincipalRepayment($loan));
    }

    public function test_no_lump_sum_is_requested_at_maturity_for_an_instalment_loan(): void
    {
        $loan = $this->makeLoan();
        Carbon::setTestNow('2031-08-02 09:00:00');

        $this->assertNull(app(InvestmentWithdrawalApprovalService::class)->requestLoanPrincipalRepayment($loan));
    }

    public function test_interest_carried_over_is_paid_in_parts_without_touching_the_principal(): void
    {
        $loan = $this->makeLoan();

        $carried = $this->payouts->recordCarriedOverInterest($loan, 9255.60, Carbon::parse('2024-06-01'), Carbon::parse('2025-12-31'), $this->staff, 'From INV-A and INV-B');

        $this->assertSame(InvestmentInterestPayoutKind::CarriedOver, $carried->kind);
        $this->assertEquals(0.00, (float) $carried->principal_due);

        $partly = $this->payouts->recordPayment($carried, 3100, $this->staff, ['paid_on' => '2026-08-16']);

        $this->assertSame(InvestmentInterestPayoutStatus::processing, $partly->status);
        $this->assertEquals(6155.60, $partly->totalOutstanding());
        $this->assertEquals(40000.00, (float) $loan->fresh()->current_balance);
        $this->assertSame(0, InvestmentTransaction::where('investment_id', $loan->id)->where('type', InvestmentTransactionType::principal_repayment->value)->count());
    }

    public function test_a_payment_cannot_be_dated_in_the_future_or_exceed_what_is_owed(): void
    {
        $loan = $this->makeLoan();
        $payout = $this->firstPayout($loan);

        foreach ([[3100, ['paid_on' => '2026-12-31']], [3100.50, []]] as [$amount, $data]) {
            try {
                $this->payouts->recordPayment($payout->fresh(), $amount, $this->staff, $data);
                $this->fail('The payment should have been refused.');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->assertEquals(40000.00, (float) $loan->fresh()->current_balance);
    }

    public function test_portfolio_value_uses_the_outstanding_principal_and_unpaid_interest(): void
    {
        $loan = $this->makeLoan();
        $this->payouts->recordPayment($this->firstPayout($loan), null, $this->staff);
        $carried = $this->payouts->recordCarriedOverInterest($loan, 9255.60, Carbon::parse('2024-06-01'), Carbon::parse('2025-12-31'), $this->staff);
        $this->payouts->recordPayment($carried, 3100, $this->staff);

        $summary = app(InvestorPortfolioSummaryService::class)->compute($loan->investor_id);

        $this->assertEquals(40000.00, $summary['total_principal']);
        $this->assertEquals(round(38000 + 6155.60, 2), $summary['current_portfolio_value']);
    }

    public function test_statement_and_agreement_render_for_an_instalment_loan(): void
    {
        $loan = $this->makeLoan();
        $this->payouts->recordPayment($this->firstPayout($loan), null, $this->staff, ['paid_on' => '2026-11-01']);
        $this->payouts->recordCarriedOverInterest($loan, 9255.60, Carbon::parse('2024-06-01'), Carbon::parse('2025-12-31'), $this->staff);

        $statement = InvestmentStatementService::generatePdf($loan->investor->fresh());
        $agreement = InvestmentAgreementService::generatePdf($loan->fresh());

        $this->assertGreaterThan(1000, strlen($statement->output()));
        $this->assertGreaterThan(1000, strlen($agreement->output()));
    }

    public function test_the_portal_statement_shows_payments_and_hides_nothing_for_a_converted_tranche(): void
    {
        $loan = $this->makeLoan();
        $this->payouts->recordPayment($this->firstPayout($loan), null, $this->staff);
        $carried = $this->payouts->recordCarriedOverInterest($loan, 9255.60, Carbon::parse('2024-06-01'), Carbon::parse('2025-12-31'), $this->staff);
        $this->payouts->recordPayment($carried, 3100, $this->staff);

        $closedTranche = Investment::create([
            'investor_id' => $loan->investor_id,
            'principal_amount' => 20000,
            'start_date' => '2024-06-01',
            'status' => 'converted',
        ]);

        $user = User::create([
            'name' => 'Instalment Lender User',
            'email' => 'instalment-lender-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'investor_id' => $loan->investor_id,
            'status' => 'active',
        ]);

        $response = $this->actingAs($user)->get('/investor/my-statement');

        $response->assertOk();
        $response->assertSee($closedTranche->reference);
        $response->assertSee('Carried into a new tranche');
        $response->assertSee('outstanding $38,000.00', false);
        $response->assertSee('6,155.60');
        $response->assertSee('As funds allow');
        $response->assertSee('Partly paid');

        $payoutsPage = $this->actingAs($user)->get('/investor/investment-interest-payouts');

        $payoutsPage->assertOk();
        $payoutsPage->assertSee('Interest carried over');
        $payoutsPage->assertSee('6,155.60');
        $payoutsPage->assertSee('Partly paid');
    }

    public function test_interest_carried_over_can_be_dated_from_when_it_became_owed(): void
    {
        $loan = $this->makeLoan();

        $carried = $this->payouts->recordCarriedOverInterest($loan, 500, Carbon::parse('2025-01-01'), Carbon::parse('2025-12-31'), $this->staff, null, Carbon::parse('2026-08-01'));

        $this->assertSame('2026-08-01', $carried->due_date->toDateString());
        $this->assertSame('Due', $carried->statusLabel());
    }
}
