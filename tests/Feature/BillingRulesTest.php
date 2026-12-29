<?php

namespace Tests\Feature;

use App\Enums\ShipmentPaymentAttemptStatus;
use App\Enums\TaxTreatment;
use App\Models\Branch;
use App\Models\Client;
use App\Models\ItemType;
use App\Models\PaymentReminder;
use App\Models\Product;
use App\Models\Receiver;
use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentPaymentAttempt;
use App\Notifications\PaymentDefaultersDigest;
use App\Notifications\ShipmentAlert;
use App\Service\SystemSetting;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\ImportTaxCalculator;
use App\Services\Billing\LateFeeService;
use App\Services\Billing\PaymentReminderService;
use App\Services\Billing\ShipmentTaxService;
use App\Services\Billing\ShipmentTotals;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The 2027 billing rules: import tax on items, the 30-day due date, the one-time late fee
 * and the reminders around it. Nothing here may touch a shipment from before 2027.
 */
class BillingRulesTest extends TestCase
{
    use DatabaseTransactions;

    private Branch $branch;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Http::fake();
        $this->travelTo('2027-02-01 15:00:00');

        $suffix = Str::random(8);
        $this->branch = Branch::create([
            'name' => 'Billing Branch', 'slug' => 'billing-'.$suffix, 'country' => 'USA', 'state' => 'Ohio',
            'address' => '1 Test Street', 'email' => "billing-{$suffix}@example.com", 'phone' => '0200000000',
        ]);
        $this->client = Client::create([
            'branch_id' => $this->branch->id, 'name' => 'Ama Sender', 'phone' => '+16145550100', 'email' => "ama-{$suffix}@example.com",
        ]);
    }

    /* ---------- Totals ---------- */

    public function test_the_total_adds_every_charge_and_a_discount_cannot_eat_the_late_fee(): void
    {
        $this->assertSame(1135.0, ShipmentTotals::compute(1000, 50, 20, 30, 120, 15));
        $this->assertSame(15.0, ShipmentTotals::compute(100, 500, lateFee: 15));
    }

    /* ---------- Tax ---------- */

    public function test_commercial_tax_builds_up_the_way_customs_does(): void
    {
        $tax = ImportTaxCalculator::breakdown(1000, 20, TaxTreatment::Commercial, config('billing.tax_rates'));

        $this->assertSame(200.0, $tax['duty']);
        $this->assertSame(34.5, $tax['levies']);
        $this->assertSame(60.0, $tax['nhil_getfund']);
        $this->assertSame(189.0, $tax['vat']);
        $this->assertSame(483.5, $tax['total']);
    }

    public function test_personal_goods_pay_the_single_rate_and_exempt_goods_pay_nothing(): void
    {
        $rates = config('billing.tax_rates');

        $this->assertSame(100.0, ImportTaxCalculator::breakdown(1000, 20, TaxTreatment::Personal, $rates)['total']);
        $this->assertSame(0.0, ImportTaxCalculator::breakdown(1000, 20, TaxTreatment::Exempt, $rates)['total']);
        $this->assertGreaterThan(100.0, ImportTaxCalculator::breakdown(1000, 10, TaxTreatment::Personal, $rates, true)['total']);
    }

    public function test_tax_is_added_to_a_2027_shipment_from_its_items(): void
    {
        $shipment = $this->shipment(500);
        $this->item($shipment, ItemType::factory()->create(['typical_value_usd' => 100]), quantity: 2, declared: 800);

        app(ShipmentTaxService::class)->apply($shipment);
        $shipment->refresh();

        $this->assertEquals(80, $shipment->import_tax);
        $this->assertEquals(580, $shipment->total);
        $this->assertEquals(500, $shipment->revenue);

        app(ShipmentTaxService::class)->apply($shipment);
        $this->assertEquals(580, $shipment->fresh()->total, 'Applying twice must not add the tax twice.');
    }

    public function test_a_missing_goods_value_uses_the_typical_value_and_zero_means_zero(): void
    {
        $type = ItemType::factory()->create(['typical_value_usd' => 100]);

        $assumed = $this->shipment(500);
        $item = $this->item($assumed, $type, quantity: 3);
        app(ShipmentTaxService::class)->apply($assumed);
        $this->assertEquals(300, $item->fresh()->taxable_value);
        $this->assertNull($item->fresh()->declared_value);
        $this->assertEquals(30, $assumed->fresh()->import_tax);

        $worthless = $this->shipment(500);
        $this->item($worthless, $type, declared: 0);
        app(ShipmentTaxService::class)->apply($worthless);
        $this->assertEquals(0, $worthless->fresh()->import_tax);
    }

    public function test_vehicle_duty_is_shown_but_not_billed_until_staff_enter_the_assessment(): void
    {
        $shipment = $this->shipment(1500);
        $this->item($shipment, ItemType::factory()->vehicle()->create(), declared: 10000);

        app(ShipmentTaxService::class)->apply($shipment);
        $shipment->refresh();
        $this->assertEquals(1500, $shipment->total);
        $this->assertGreaterThan(3000, $shipment->import_tax_estimate_unbilled);

        $shipment->update(['vehicle_tax_billed' => 4200]);
        app(ShipmentTaxService::class)->apply($shipment);
        $shipment->refresh();
        $this->assertEquals(4200, $shipment->import_tax);
        $this->assertEquals(5700, $shipment->total);
        $this->assertEquals(0, $shipment->import_tax_estimate_unbilled);
    }

    public function test_fee_lines_such_as_handling_are_not_taxed(): void
    {
        $shipment = $this->shipment(500);
        $this->item($shipment, ItemType::factory()->fee()->create(), declared: 900);

        app(ShipmentTaxService::class)->apply($shipment);

        $this->assertEquals(0, $shipment->fresh()->import_tax);
    }

    public function test_a_later_rate_change_leaves_an_issued_invoice_alone(): void
    {
        $shipment = $this->shipment(500);
        $this->item($shipment, ItemType::factory()->create(), declared: 1000);
        app(ShipmentTaxService::class)->apply($shipment);

        BillingSettings::set('tax_rate_personal', 25);
        app(ShipmentTaxService::class)->apply($shipment->refresh());
        $this->assertEquals(100, $shipment->fresh()->import_tax);

        $next = $this->shipment(500);
        $this->item($next, ItemType::factory()->create(), declared: 1000);
        app(ShipmentTaxService::class)->apply($next);
        $this->assertEquals(250, $next->fresh()->import_tax);
    }

    public function test_a_staff_override_survives_recalculation(): void
    {
        $shipment = $this->shipment(500, ['import_tax' => 40, 'import_tax_overridden' => true, 'total' => 540]);
        $this->item($shipment, ItemType::factory()->create(), declared: 1000);

        app(ShipmentTaxService::class)->apply($shipment);

        $this->assertEquals(40, $shipment->fresh()->import_tax);
        $this->assertEquals(540, $shipment->fresh()->total);
    }

    public function test_an_unpriced_or_older_shipment_is_not_taxed(): void
    {
        $unpriced = $this->shipment(0);
        $this->item($unpriced, ItemType::factory()->create(), declared: 1000);
        app(ShipmentTaxService::class)->apply($unpriced);
        $this->assertEquals(0, $unpriced->fresh()->total);

        $this->travelTo('2026-12-31 23:59:00');
        $old = $this->shipment(500);
        $this->item($old, ItemType::factory()->create(), declared: 1000);
        $this->travelTo('2027-02-01 15:00:00');
        app(ShipmentTaxService::class)->apply($old);

        $this->assertEquals(0, $old->fresh()->import_tax);
        $this->assertEquals(500, $old->fresh()->total);
    }

    public function test_income_leaves_out_the_tax_held_for_customs(): void
    {
        $before = (float) Shipment::where('branch_id', $this->branch->id)->sum('revenue');
        $shipment = $this->shipment(500);
        $this->item($shipment, ItemType::factory()->create(), declared: 1000);
        app(ShipmentTaxService::class)->apply($shipment);

        $this->assertEquals(600, $shipment->fresh()->total);
        $this->assertEquals($before + 500, (float) Shipment::where('branch_id', $this->branch->id)->sum('revenue'));
    }

    /* ---------- Late fee ---------- */

    public function test_the_fee_is_charged_only_after_day_thirty(): void
    {
        $this->travelTo('2027-01-01 10:00:00');
        $shipment = $this->shipment(1000);
        $this->assertSame('2027-01-31', $shipment->payment_due_at->toDateString());

        $this->runLateFeesOn('2027-01-31 13:00:00');
        $this->assertEquals(0, $shipment->fresh()->late_fee);

        $this->runLateFeesOn('2027-02-01 13:00:00');
        $this->assertEquals(15, $shipment->fresh()->late_fee);
        $this->assertEquals(1015, $shipment->fresh()->total);
        Notification::assertSentOnDemand(ShipmentAlert::class, fn (ShipmentAlert $alert): bool => $alert->event === 'late_fee_applied');
    }

    public function test_the_fee_is_charged_once_however_often_the_job_runs(): void
    {
        $shipment = $this->overdue(1000);

        foreach (['2027-03-05 13:00:00', '2027-03-06 13:00:00', '2027-06-01 13:00:00'] as $day) {
            $this->runLateFeesOn($day);
        }

        $this->assertEquals(15, $shipment->fresh()->late_fee);
        $this->assertEquals(1015, $shipment->fresh()->total);
    }

    public function test_a_shipment_from_2026_never_gets_a_fee_or_a_reminder(): void
    {
        $this->travelTo('2026-12-31 23:00:00');
        $old = $this->shipment(1000);
        $this->assertNull($old->payment_due_at);

        $this->runLateFeesOn('2027-02-15 13:00:00');
        $this->artisan('app:send-payment-reminders')->assertSuccessful();

        $this->assertEquals(0, $old->fresh()->late_fee);
        $this->assertSame(0, PaymentReminder::where('shipment_id', $old->id)->count());
    }

    public function test_a_part_payment_lowers_the_fee_and_a_full_one_avoids_it(): void
    {
        $part = $this->overdue(1000);
        $this->pay($part, 600, '2027-02-20');
        $full = $this->overdue(1000);
        $this->pay($full, 1000, '2027-02-20');

        $this->runLateFeesOn('2027-03-10 13:00:00');

        $this->assertEquals(6, $part->fresh()->late_fee);
        $this->assertEquals(0, $full->fresh()->late_fee);
    }

    public function test_cash_paid_on_time_but_recorded_late_reverses_the_fee(): void
    {
        $shipment = $this->overdue(1000);
        $this->runLateFeesOn('2027-03-10 13:00:00');
        $this->assertEquals(15, $shipment->fresh()->late_fee);

        $this->pay($shipment, 1000, '2027-02-25');

        $shipment->refresh();
        $this->assertEquals(0, $shipment->late_fee);
        $this->assertEquals(1000, $shipment->total);
        $this->assertSame('paid', $shipment->payment_status);
    }

    public function test_paying_after_the_fee_does_not_remove_it(): void
    {
        $shipment = $this->overdue(1000);
        $this->runLateFeesOn('2027-03-10 13:00:00');

        $this->pay($shipment, 1000, '2027-03-10');

        $this->assertEquals(15, $shipment->fresh()->late_fee);
        $this->assertSame('partial', $shipment->fresh()->payment_status);
        $this->assertEquals(15, $shipment->fresh()->outstanding_balance);
    }

    public function test_a_waived_fee_never_comes_back(): void
    {
        $shipment = $this->overdue(1000);
        $this->runLateFeesOn('2027-03-10 13:00:00');

        app(LateFeeService::class)->waive($shipment, 'Port strike');
        $this->assertEquals(1000, $shipment->fresh()->total);

        $this->runLateFeesOn('2027-03-11 13:00:00');
        $this->assertEquals(0, $shipment->fresh()->late_fee);
    }

    public function test_a_checkout_still_being_confirmed_holds_the_fee_back(): void
    {
        $shipment = $this->overdue(1000);
        $this->travelTo('2027-03-10 13:00:00');
        ShipmentPaymentAttempt::create([
            'shipment_id' => $shipment->id, 'source' => 'test', 'reference' => 'PSK-'.Str::random(10), 'amount_usd' => 1000, 'fee_usd' => 0, 'currency' => 'USD', 'amount_subunit' => 100000,
            'status' => ShipmentPaymentAttemptStatus::Pending,
        ]);

        $this->assertSame(0.0, app(LateFeeService::class)->assess($shipment));

        $this->travelTo('2027-03-12 13:00:00');
        $this->assertSame(15.0, app(LateFeeService::class)->assess($shipment));
    }

    public function test_a_shipment_priced_later_gets_thirty_days_from_then(): void
    {
        $this->travelTo('2027-01-05 10:00:00');
        $shipment = $this->shipment(0);
        $this->assertNull($shipment->payment_due_at);

        $this->travelTo('2027-02-01 10:00:00');
        $shipment->update(['shipping_cost' => 400, 'total' => 400]);

        $this->assertSame('2027-03-03', $shipment->fresh()->payment_due_at->toDateString());
    }

    public function test_cancelled_shipments_and_a_switched_off_fee_are_left_alone(): void
    {
        $cancelled = $this->overdue(1000, ['status' => 'cancelled']);
        $this->runLateFeesOn('2027-03-10 13:00:00');
        $this->assertEquals(0, $cancelled->fresh()->late_fee);

        BillingSettings::set('late_fee_enabled', false);
        $shipment = $this->overdue(1000);
        $this->runLateFeesOn('2027-04-10 13:00:00');
        $this->assertEquals(0, $shipment->fresh()->late_fee);
    }

    public function test_a_dry_run_changes_nothing(): void
    {
        $shipment = $this->overdue(1000);
        $this->travelTo('2027-03-10 13:00:00');

        $this->artisan('app:apply-late-fees', ['--dry-run' => true])->assertSuccessful();
        $this->artisan('app:send-payment-reminders', ['--dry-run' => true])->assertSuccessful();

        $this->assertEquals(0, $shipment->fresh()->late_fee);
        $this->assertSame(0, PaymentReminder::where('shipment_id', $shipment->id)->count());
    }

    /* ---------- Reminders ---------- */

    public function test_each_reminder_goes_out_once_and_stops_when_paid(): void
    {
        $this->travelTo('2027-02-01 10:00:00');
        $shipment = $this->shipment(1000);

        for ($day = Carbon::parse('2027-02-02 14:00:00'); $day->lte('2027-03-25'); $day = $day->copy()->addDay()) {
            $this->travelTo($day);
            $this->artisan('app:send-payment-reminders')->assertSuccessful();
        }

        $this->assertSame(['before_7', 'due', 'overdue_15'], $this->stages($shipment));

        $this->pay($shipment, 1000, '2027-03-25');
        $this->travelTo('2027-04-02 14:00:00');
        $this->artisan('app:send-payment-reminders')->assertSuccessful();
        $this->assertCount(3, $this->stages($shipment));
    }

    public function test_staff_can_remind_an_older_debt_once_a_day(): void
    {
        $this->travelTo('2026-06-01 10:00:00');
        $old = $this->shipment(300);
        $this->travelTo('2027-02-01 15:00:00');
        $service = app(PaymentReminderService::class);

        $this->assertTrue($service->sendManually($old));
        $this->assertFalse($service->sendManually($old));
        $this->travel(1)->days();
        $this->assertTrue($service->sendManually($old));
    }

    public function test_the_weekly_digest_reaches_staff(): void
    {
        SystemSetting::set('admin_alert_emails', 'office@example.com');
        $this->overdue(1000);
        $this->travelTo('2027-03-15 08:00:00');

        $this->artisan('app:payment-defaulters-digest')->assertSuccessful();

        Notification::assertSentOnDemand(PaymentDefaultersDigest::class);
    }

    /* ---------- What customers see ---------- */

    public function test_the_invoice_itemises_tax_due_date_vehicle_duty_and_late_fee(): void
    {
        $shipment = $this->shipment(1500);
        $this->item($shipment, ItemType::factory()->create(), declared: 800);
        $this->item($shipment, ItemType::factory()->vehicle()->create(), declared: 10000);
        app(ShipmentTaxService::class)->apply($shipment);

        $this->get(route('shipping-invoice', $shipment->id))
            ->assertOk()
            ->assertSeeInOrder(['Goods value', '$800.00', 'Import duty &amp; taxes (10% of goods value, vehicles excluded)', '$80.00', '$1,580.00', 'Please pay in full by 3 March 2027.', 'Vehicle duty, payable on clearance'], false)
            ->assertDontSee('Late payment fee');

        $this->runLateFeesOn('2027-03-10 13:00:00');
        $this->get(route('shipping-invoice', $shipment->id))->assertSeeInOrder(['Late payment fee (1.5%)', '$23.70', '$1,603.70']);
        $this->get(route('public-shipment-view', $shipment->fresh()->public_view_token))->assertOk()->assertSee('Late Payment Fee')->assertSee('$80.00');
    }

    public function test_an_invoice_from_before_2027_looks_as_it_did(): void
    {
        $this->travelTo('2026-11-01 10:00:00');
        $shipment = $this->shipment(500);
        $this->item($shipment, ItemType::factory()->create());

        $this->get(route('shipping-invoice', $shipment->id))
            ->assertOk()
            ->assertDontSee('Goods value')
            ->assertDontSee('Import duty')
            ->assertDontSee('Please pay in full by');
    }

    /* ---------- Helpers ---------- */

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function shipment(float $cost, array $overrides = []): Shipment
    {
        $shipment = Shipment::create([
            'client_id' => $this->client->id, 'branch_id' => $this->branch->id,
            'origin_branch_id' => 'Ohio', 'destination_branch_id' => 'Ghana', 'status' => 'warehouse',
            'shipping_reference' => 'BILL-'.Str::random(8), 'tracking_number' => Shipment::generateTrackingNumber(),
            'public_view_token' => (string) Str::uuid(),
            'shipping_cost' => $cost, 'discount' => 0, 'vat' => 0, 'insurance' => 0, 'total' => $cost,
            ...$overrides,
        ]);

        return $shipment->refresh();
    }

    /**
     * Created 1 February, so due 3 March 2027.
     *
     * @param  array<string, mixed>  $overrides
     */
    private function overdue(float $cost, array $overrides = []): Shipment
    {
        $this->travelTo('2027-02-01 10:00:00');

        return $this->shipment($cost, $overrides);
    }

    private function item(Shipment $shipment, ItemType $type, int $quantity = 1, ?float $declared = null): ShipmentItem
    {
        $receiver = Receiver::firstOrCreate(['shipment_id' => $shipment->id], ['receiver_name' => 'Kofi', 'receiver_phone' => '+233243852617']);

        return ShipmentItem::create([
            'shipment_id' => $shipment->id, 'receiver_id' => $receiver->id,
            'product_id' => Product::create(['name' => 'Thing '.Str::random(8), 'category' => 'general', 'value' => 0, 'item_type_id' => $type->id])->id,
            'quantity' => $quantity, 'item_cost' => 100, 'declared_value' => $declared,
        ]);
    }

    private function pay(Shipment $shipment, float $amount, string $on): void
    {
        $shipment->payments()->create([
            'branch_id' => $this->branch->id, 'amount' => $amount, 'amount_usd' => $amount, 'currency' => 'USD',
            'paying_method' => 'CASH', 'paid_on' => $on, 'payment_ref' => 'PAY-'.Str::random(8), 'payment_type' => 'credit',
        ]);
    }

    private function runLateFeesOn(string $when): void
    {
        $this->travelTo($when);
        $this->artisan('app:apply-late-fees')->assertSuccessful();
    }

    /**
     * @return list<string>
     */
    private function stages(Shipment $shipment): array
    {
        return PaymentReminder::where('shipment_id', $shipment->id)->orderBy('sent_at')->pluck('stage')->all();
    }
}
