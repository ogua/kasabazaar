<?php

namespace Tests\Feature;

use App\Filament\Pages\ContainerLoad;
use App\Models\Branch;
use App\Models\Client;
use App\Models\ItemType;
use App\Models\Product;
use App\Models\Shipment;
use App\Models\ShipmentContainer;
use App\Models\ShipmentItem;
use App\Models\User;
use App\Services\ContainerLoadService;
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
 * The staff Container Load page: how full a real container is, what could not be measured, and
 * whether another shipment would fit.
 */
class ContainerLoadTest extends TestCase
{
    use DatabaseTransactions;

    private const CONTAINER = 98765;

    private Branch $branch;

    private int $sequence = 0;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Http::fake();
        $this->branch = $this->branch();
        $this->signIn(['view_any_shipment', 'view_shipment', 'update_shipment', 'update_product']);
    }

    public function test_the_fill_uses_a_forty_foot_high_cube_and_shares_add_up(): void
    {
        $box = $this->product(['length_in' => 48, 'width_in' => 40, 'height_in' => 48]);
        $this->shipment([[$box, 10]]);
        $this->shipment([[$box, 5]]);

        $load = $this->load();

        $capacity = 473 * 92 * 106 / 1728 * 0.85;
        $this->assertSame('40hc', $load['type']);
        $this->assertEqualsWithDelta(15 * 48 * 40 * 48 / 1728 / $capacity * 100, $load['fill']['fill'], 0.1);
        $this->assertEqualsWithDelta($load['fill']['fill'], $load['shipments']->sum('share'), 0.2);
        $this->assertSame('space', $load['status']);
    }

    public function test_the_recorded_size_changes_the_fill(): void
    {
        $this->shipment([[$this->product(['length_in' => 48, 'width_in' => 40, 'height_in' => 48]), 15]]);
        $before = $this->load()['fill']['fill'];

        ShipmentContainer::create(['container_number' => self::CONTAINER, 'container_type' => '20ft']);

        $this->assertGreaterThan($before * 2, $this->load()['fill']['fill']);
    }

    public function test_items_without_a_size_are_reported_and_fees_are_ignored(): void
    {
        $unknown = Product::create(['name' => 'zzqx mystery', 'category' => 'general', 'value' => 1]);
        $fee = $this->product(ItemType::factory()->fee()->raw());
        $this->shipment([[$this->product(), 1], [$unknown, 3], [$fee, 9]]);

        $load = $this->load();

        $this->assertSame(4, $load['pieces']);
        $this->assertSame(3, $load['unsized_pieces']);
        $this->assertSame('zzqx mystery', $load['unsized'][0]['name']);
        $this->assertSame('unknown', $load['status']);
    }

    public function test_a_vehicle_booked_under_a_box_product_has_no_usable_size(): void
    {
        $shipment = $this->shipment([[$this->product(), 1]]);
        $shipment->items()->first()->update(['is_vehicle' => true]);

        $this->assertSame(1, $this->load()['unsized_pieces']);
    }

    public function test_vehicles_fill_the_floor_and_make_it_full(): void
    {
        $this->shipment([[$this->product(ItemType::factory()->vehicle()->raw()), 3]]);

        $load = $this->load();

        $this->assertSame('floor', $load['fill']['limited_by']);
        $this->assertSame('full', $load['status']);
    }

    public function test_a_shipment_can_be_tried_without_moving_it(): void
    {
        $car = $this->product(ItemType::factory()->vehicle()->raw());
        $this->shipment([[$car, 2]]);
        $small = $this->shipment([[$this->product(), 1]], self::CONTAINER + 1);
        $large = $this->shipment([[$car, 1]], self::CONTAINER + 1);

        $this->assertSame('yes', $this->load($small)['trial']['verdict']);
        $this->assertSame('no', $this->load($large)['trial']['verdict']);
        $this->assertEquals(self::CONTAINER + 1, $large->fresh()->container_number);
    }

    public function test_the_page_shows_the_load_and_saves_the_size_and_full_mark(): void
    {
        $shipment = $this->shipment([[$this->product(), 2]]);
        $other = $this->shipment([[$this->product(), 2]], self::CONTAINER, $this->branch());

        Livewire::withQueryParams(['container' => (string) self::CONTAINER])
            ->test(ContainerLoad::class)
            ->assertOk()
            ->assertSee('Space left')
            ->assertSee($shipment->shipping_reference)
            ->assertSee('Other branches (1 shipment)')
            ->assertDontSee($other->shipping_reference)
            ->callAction('container_details', ['container_type' => '20ft', 'is_full' => true])
            ->assertHasNoActionErrors()
            ->assertSee('Full (marked by staff)');

        $container = ShipmentContainer::where('container_number', self::CONTAINER)->sole();
        $this->assertSame('20ft', $container->container_type);
        $this->assertSame('26', $container->container_year);
        $this->assertNotNull($container->marked_full_at);
        $this->assertFalse((bool) $container->fresh()->is_cleared);
    }

    public function test_the_page_finds_containers_by_client_and_tries_a_shipment(): void
    {
        $inside = $this->shipment([[$this->product(), 1]]);
        $outside = $this->shipment([[$this->product(), 1]], self::CONTAINER + 1);

        $page = Livewire::test(ContainerLoad::class)->assertOk()->assertSee('Choose a container to see how full it is');
        $options = fn (string $field, string $search): array => $page->instance()->getForm('form')->getComponent($field)->getSearchResults($search);

        $this->assertSame([self::CONTAINER], array_keys($options('container', $inside->client->name)));
        $this->assertSame([self::CONTAINER], array_keys($options('container', 'CON'.self::CONTAINER)));

        $page->set('container', (string) self::CONTAINER);
        $this->assertSame([$outside->id], array_keys($options('trial', $outside->client->name)));
        $this->assertSame([], $options('trial', $inside->client->name));

        $page->set('trial', $outside->id)->assertSee('It should fit');
    }

    public function test_another_branchs_container_is_not_shown(): void
    {
        $this->shipment([[$this->product(), 1]], self::CONTAINER, $this->branch());

        Livewire::withQueryParams(['container' => (string) self::CONTAINER])
            ->test(ContainerLoad::class)
            ->assertSee('This branch has no shipments in that container')
            ->assertActionHidden('container_details');
    }

    public function test_permissions_guard_the_page_and_its_action(): void
    {
        $this->shipment([[$this->product(), 1]]);

        $this->signIn(['view_any_shipment']);
        Livewire::withQueryParams(['container' => (string) self::CONTAINER])
            ->test(ContainerLoad::class)
            ->assertOk()
            ->assertActionHidden('container_details');

        $this->signIn([]);
        Livewire::test(ContainerLoad::class)->assertForbidden();
    }

    /**
     * @return array<string, mixed>
     */
    private function load(?Shipment $extra = null): array
    {
        return app(ContainerLoadService::class)->load(self::CONTAINER, $extra);
    }

    /**
     * @param  list<string>  $permissions
     */
    private function signIn(array $permissions): void
    {
        $role = Role::create(['name' => 'loader-'.Str::random(8), 'guard_name' => 'web']);
        foreach ($permissions as $permission) {
            $role->givePermissionTo(Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']));
        }

        $user = User::factory()->create(['status' => 'active']);
        $user->assignRole($role);
        $user->branches()->attach($this->branch);
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->branch);
    }

    private function branch(): Branch
    {
        return Branch::create([
            'name' => 'Load Branch '.Str::random(5), 'slug' => 'load-'.Str::random(8), 'country' => 'USA', 'state' => 'Ohio',
            'address' => '1 Test Street', 'email' => 'load-'.Str::random(6).'@example.com', 'phone' => '0200000000',
        ]);
    }

    /**
     * @param  array<string, mixed>  $type
     */
    private function product(array $type = []): Product
    {
        $itemType = ItemType::factory()->create($type);

        return Product::create(['name' => $itemType->name, 'category' => 'general', 'value' => 1, 'item_type_id' => $itemType->id]);
    }

    /**
     * @param  list<array{0: Product, 1: int}>  $items
     */
    private function shipment(array $items, int $container = self::CONTAINER, ?Branch $branch = null): Shipment
    {
        $branch ??= $this->branch;
        $client = Client::create(['branch_id' => $branch->id, 'name' => 'Client '.Str::random(8), 'phone' => '+16145550100', 'email' => Str::random(8).'@example.com']);
        $shipment = Shipment::create([
            'client_id' => $client->id, 'branch_id' => $branch->id, 'origin_branch_id' => 'Ohio', 'destination_branch_id' => 'Ghana',
            'status' => 'warehouse', 'shipping_reference' => "CON{$container}-26-C1-".++$this->sequence, 'tracking_number' => Shipment::generateTrackingNumber(),
            'shipping_cost' => 0, 'discount' => 0, 'vat' => 0, 'insurance' => 0, 'total' => 0,
        ]);

        foreach ($items as [$product, $quantity]) {
            ShipmentItem::create(['shipment_id' => $shipment->id, 'receiver_id' => (string) Str::uuid(), 'product_id' => $product->id, 'quantity' => $quantity, 'item_cost' => 0]);
        }

        return $shipment;
    }
}
