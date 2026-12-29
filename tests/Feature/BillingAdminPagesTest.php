<?php

namespace Tests\Feature;

use App\Filament\Pages\BillingSettingsPage;
use App\Filament\Pages\PaymentDefaulters;
use App\Filament\Resources\ItemTypeResource\Pages\CreateItemType;
use App\Filament\Resources\ItemTypeResource\Pages\EditItemType;
use App\Filament\Resources\ItemTypeResource\Pages\ListItemTypes;
use App\Filament\Resources\ProductResource\Pages\ListProducts;
use App\Filament\Resources\ShipmentResource\Pages\CreateShipment;
use App\Models\Branch;
use App\Models\Client;
use App\Models\ItemType;
use App\Models\PaymentReminder;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Billing\BillingSettings;
use App\Services\Billing\LateFeeService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The admin screens for item types, tax and late-fee settings and payment defaulters, and
 * the shipment wizard's live totals.
 */
class BillingAdminPagesTest extends TestCase
{
    use DatabaseTransactions;

    private Branch $branch;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Http::fake();
        $this->travelTo('2027-02-01 10:00:00');

        $this->branch = Branch::create([
            'name' => 'Billing Admin Branch', 'slug' => 'billing-admin-'.Str::random(8), 'country' => 'USA', 'state' => 'Ohio',
            'address' => '1 Test Street', 'email' => 'billing-'.Str::random(6).'@example.com', 'phone' => '0200000000',
        ]);

        $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        foreach (['shipment', 'product', 'payment'] as $resource) {
            foreach (['view_any', 'view', 'create', 'update', 'delete'] as $ability) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => "{$ability}_{$resource}", 'guard_name' => 'web']));
            }
        }

        $admin = User::factory()->create(['status' => 'active']);
        $admin->assignRole($role);
        $admin->branches()->attach($this->branch);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->branch);
    }

    public function test_vat_stays_in_the_wizard_total_when_items_change(): void
    {
        $type = ItemType::factory()->create(['typical_value_usd' => 0]);
        $box = Product::create(['name' => 'Wizard box', 'category' => 'general', 'value' => 100, 'item_type_id' => $type->id]);

        $page = Livewire::test(CreateShipment::class);
        $receiver = array_key_first($page->get('data.receivers'));
        $item = array_key_first($page->get("data.receivers.{$receiver}.items"));
        $path = "data.receivers.{$receiver}.items.{$item}";

        $page->set("{$path}.product_id", $box->id)
            ->set("{$path}.item_cost", 200)
            ->set("{$path}.declared_value", 0)
            ->set('data.vat_percentage', 10);
        $this->assertEquals(220, $page->get('data.total'));

        $page->set("{$path}.item_cost", 300);
        $this->assertEquals(330, $page->get('data.total'), 'The VAT must follow the new item price, not vanish.');

        $page->set("{$path}.declared_value", 500);
        $this->assertEquals(380, $page->get('data.total'), 'Import tax of 10% on $500 joins the total.');

        $page->set('data.tax_treatment', 'exempt');
        $this->assertEquals(330, $page->get('data.total'));
    }

    public function test_staff_manage_item_types(): void
    {
        $type = ItemType::factory()->create(['name' => 'Test crate']);

        Livewire::test(ListItemTypes::class)->assertOk()->searchTable('Test crate')->assertCanSeeTableRecords([$type]);
        Livewire::test(CreateItemType::class)->assertOk();
        Livewire::test(EditItemType::class, ['record' => $type->getKey()])
            ->assertOk()
            ->fillForm(['price_usd' => 123])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals(123, $type->fresh()->price_usd);
    }

    public function test_products_without_a_size_can_be_listed_and_given_a_type(): void
    {
        $type = ItemType::factory()->create();
        $unsized = Product::create(['name' => 'zzqx mystery', 'category' => 'general', 'value' => 1]);
        $sized = Product::create(['name' => 'zzqx known', 'category' => 'general', 'value' => 1, 'item_type_id' => $type->id]);

        Livewire::test(ListProducts::class)
            ->searchTable('zzqx')
            ->filterTable('needs_size_review')
            ->assertCanSeeTableRecords([$unsized])
            ->assertCanNotSeeTableRecords([$sized])
            ->callTableBulkAction('set_item_type', [$unsized], ['item_type_id' => $type->id]);

        $this->assertSame($type->id, $unsized->fresh()->item_type_id);
    }

    public function test_settings_are_saved_and_used(): void
    {
        Livewire::test(BillingSettingsPage::class)
            ->assertOk()
            ->fillForm(['tax_rate_personal' => 12.5, 'late_fee_percent' => 2])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame(12.5, BillingSettings::taxRates()['personal']);
        $this->assertSame(2.0, BillingSettings::lateFeePercent());
    }

    public function test_the_defaulters_page_lists_new_and_old_debts_and_its_actions_work(): void
    {
        $this->travelTo('2026-05-01 10:00:00');
        $old = $this->shipment(400);
        $this->travelTo('2027-02-01 10:00:00');
        $new = $this->shipment(1000);
        $this->travelTo('2027-03-10 13:00:00');
        $notDue = $this->shipment(700);
        app(LateFeeService::class)->assess($new);

        $page = Livewire::test(PaymentDefaulters::class)
            ->assertOk()
            ->searchTable($new->shipping_reference)->assertCanSeeTableRecords([$new])
            ->searchTable($old->shipping_reference)->assertCanSeeTableRecords([$old])
            ->searchTable($notDue->shipping_reference)->assertCanNotSeeTableRecords([$notDue])
            ->searchTable(null);

        $page->callTableAction('remind', $old);
        $this->assertSame(1, PaymentReminder::where('shipment_id', $old->id)->count());

        $page->callTableAction('waive', $new, ['reason' => 'Agreed with manager'])->assertHasNoTableActionErrors();
        $this->assertEquals(1000, $new->fresh()->total);
        $this->assertNotNull($new->fresh()->late_fee_waived_at);
    }

    private function shipment(float $total): Shipment
    {
        $client = Client::create(['branch_id' => $this->branch->id, 'name' => 'Client '.Str::random(5), 'phone' => '+16145550100', 'email' => Str::random(8).'@example.com']);

        return Shipment::create([
            'client_id' => $client->id, 'branch_id' => $this->branch->id, 'origin_branch_id' => 'Ohio', 'destination_branch_id' => 'Ghana',
            'status' => 'warehouse', 'shipping_reference' => 'DEF-'.Str::random(8), 'tracking_number' => Shipment::generateTrackingNumber(),
            'shipping_cost' => $total, 'discount' => 0, 'vat' => 0, 'insurance' => 0, 'total' => $total,
        ]);
    }
}
