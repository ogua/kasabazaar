<?php

namespace Tests\Feature;

use App\Models\ContactMessage;
use App\Models\ItemType;
use App\Services\Billing\BillingSettings;
use App\Services\EnquirySpamFilter;
use App\Services\Estimator\ShippingEstimator;
use App\Services\ProductTypeMatcher;
use Database\Seeders\ItemTypeSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The public tools under /tools: estimates, container fill and the quote they send, plus the
 * name matching that gives products their size.
 */
class ShippingToolsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Notification::fake();
        Http::fake();
        $this->seed(ItemTypeSeeder::class);
    }

    public function test_every_tool_page_opens_and_is_linked_and_in_the_sitemap(): void
    {
        foreach (['shipping-estimator', 'container-fill', 'duty-estimator', 'cbm-calculator'] as $tool) {
            $this->get("/tools/{$tool}")->assertOk()->assertSee('Tools');
            $this->get('/sitemap.xml')->assertSee("/tools/{$tool}");
        }

        $this->get('/tools')->assertRedirect('/tools/shipping-estimator');
        $this->get('/')->assertOk()->assertSee('Get an Instant Price Estimate')->assertSee(route('tools.container-fill'));
    }

    public function test_the_estimate_prices_items_and_ignores_prices_from_the_browser(): void
    {
        ItemType::where('slug', 'barrel')->update(['price_usd' => 220, 'typical_value_usd' => 250]);

        $this->postJson('/tools/estimate', ['items' => [['type' => 'barrel', 'qty' => 2, 'price' => 1, 'price_each' => 1]], 'total' => 1])
            ->assertOk()
            ->assertJsonPath('totals.shipping', 440)
            ->assertJsonPath('totals.tax', 50)
            ->assertJsonPath('totals.estimate', 490)
            ->assertJsonPath('lines.0.value_assumed', true);
    }

    public function test_commercial_goods_and_declared_values_change_the_tax(): void
    {
        $response = $this->postJson('/tools/estimate', ['items' => [['type' => 'barrel', 'qty' => 1, 'value' => 1000]], 'treatment' => 'commercial'])->assertOk();

        $response->assertJsonPath('totals.tax', 483.5)->assertJsonPath('tax.personal', 100)->assertJsonPath('lines.0.value_assumed', false);
    }

    public function test_vehicle_duty_is_kept_out_of_the_total(): void
    {
        $totals = $this->postJson('/tools/estimate', ['items' => [['type' => 'car-sedan', 'qty' => 1]]])->assertOk()->json('totals');

        $this->assertEquals($totals['shipping'], $totals['estimate']);
        $this->assertGreaterThan(0, $totals['vehicle_tax']);
    }

    public function test_tax_switched_off_by_staff_leaves_the_total(): void
    {
        BillingSettings::set('tax_enabled', false);

        $totals = $this->postJson('/tools/estimate', ['items' => [['type' => 'barrel', 'qty' => 1]]])->json('totals');

        $this->assertEquals($totals['shipping'], $totals['estimate']);
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function badLists(): array
    {
        return [
            'nothing' => [['items' => []]],
            'negative quantity' => [['items' => [['type' => 'barrel', 'qty' => -3]]]],
            'huge quantity' => [['items' => [['type' => 'barrel', 'qty' => 100000]]]],
            'custom item without a size' => [['items' => [['name' => 'Crate', 'qty' => 1]]]],
            'negative size' => [['items' => [['length' => -5, 'width' => 5, 'height' => 5, 'qty' => 1]]]],
            'negative value' => [['items' => [['type' => 'barrel', 'qty' => 1, 'value' => -100]]]],
            'exempt is for staff only' => [['items' => [['type' => 'barrel', 'qty' => 1]], 'treatment' => 'exempt']],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    #[DataProvider('badLists')]
    public function test_a_bad_list_is_refused(array $payload): void
    {
        $this->postJson('/tools/estimate', $payload)->assertUnprocessable();
    }

    public function test_an_item_no_longer_offered_is_skipped(): void
    {
        ItemType::where('slug', 'barrel')->update(['show_on_website' => false]);

        $this->postJson('/tools/estimate', ['items' => [['type' => 'barrel', 'qty' => 1], ['type' => 'tote-27', 'qty' => 1]]])
            ->assertOk()
            ->assertJsonCount(1, 'lines')
            ->assertJsonPath('lines.0.index', 1);
    }

    public function test_custom_items_are_priced_by_size_and_big_ones_are_left_to_staff(): void
    {
        $estimator = app(ShippingEstimator::class);
        $price = fn (array $item): ?float => $estimator->estimate([['qty' => 1, ...$item]])['lines'][0]['price'];

        $small = $price(['length' => 12, 'width' => 12, 'height' => 12, 'weight' => 10]);
        $large = $price(['length' => 36, 'width' => 30, 'height' => 30, 'weight' => 100]);

        $this->assertGreaterThan(0, $small);
        $this->assertGreaterThan($small, $large);
        $this->assertNull($price(['length' => 100, 'width' => 80, 'height' => 80, 'weight' => 500]));
        $this->assertNull($price(['length' => 24, 'width' => 24, 'height' => 24, 'weight' => 5000]));
    }

    public function test_a_container_fills_by_space_weight_or_floor(): void
    {
        $fill = fn (string $type, int $qty): array => app(ShippingEstimator::class)->estimate([['type' => $type, 'qty' => $qty]])['containers']['20ft'];

        $this->assertSame('space', $fill('bedding', 50)['limited_by']);
        $this->assertSame('weight', $fill('tiles', 200)['limited_by']);
        $this->assertSame('floor', $fill('fridge', 5)['limited_by']);

        $this->assertTrue($fill('car-sedan', 1)['fits']);
        $this->assertFalse($fill('car-sedan', 2)['fits'], 'Two cars do not fit end to end in 20 ft, though their volume would.');
        $this->assertTrue(app(ShippingEstimator::class)->estimate([['type' => 'car-sedan', 'qty' => 2]])['containers']['40ft']['fits']);
    }

    public function test_an_item_too_big_for_the_door_is_named(): void
    {
        $estimate = app(ShippingEstimator::class)->estimate([
            ['name' => 'Boat', 'length' => 200, 'width' => 100, 'height' => 100, 'weight' => 900, 'qty' => 1],
        ]);

        $this->assertSame(['Boat'], $estimate['containers']['40hc']['does_not_fit']);
        $this->assertStringContainsString('Boat', $estimate['advice']['text']);
        $this->assertNull($estimate['advice']['container']);
    }

    public function test_small_loads_are_advised_to_share_and_huge_ones_to_split(): void
    {
        $advice = fn (int $barrels): array => app(ShippingEstimator::class)->estimate([['type' => 'barrel', 'qty' => $barrels]])['advice'];

        $this->assertStringContainsString('Shared', $advice(3)['title']);
        $this->assertStringContainsString('full 20 ft', $advice(70)['title']);
        $this->assertStringContainsString('containers', $advice(500)['title']);
    }

    public function test_a_quote_from_the_tools_reaches_staff_with_our_own_figures(): void
    {
        ItemType::where('slug', 'barrel')->update(['price_usd' => 220]);

        $this->post(route('website.enquiries.store'), [
            ...$this->openedForm(),
            'form_type' => 'quote', 'name' => 'Ama', 'email' => 'ama@example.com', 'phone' => '+16145550100', 'departure' => 'Ohio',
            'plan' => json_encode(['items' => [['type' => 'barrel', 'qty' => 2, 'price' => 1]], 'treatment' => 'personal']),
        ])->assertOk();

        $message = ContactMessage::latest('created_at')->firstWhere('email', 'ama@example.com')->message;
        $this->assertStringContainsString('2 x Barrel (55 gallon)', $message);
        $this->assertStringContainsString('$440.00', $message);
    }

    public function test_a_broken_list_does_not_lose_the_enquiry(): void
    {
        $this->post(route('website.enquiries.store'), [
            ...$this->openedForm(),
            'form_type' => 'quote', 'name' => 'Kojo', 'email' => 'kojo@example.com', 'phone' => '+16145550101',
            'plan' => json_encode(['items' => [['type' => 'barrel', 'qty' => -1]]]),
        ])->assertOk();

        $this->assertDatabaseHas('contact_messages', ['email' => 'kojo@example.com']);
    }

    public function test_the_seeder_never_overwrites_what_staff_changed(): void
    {
        ItemType::where('slug', 'barrel')->update(['price_usd' => 999]);

        $this->seed(ItemTypeSeeder::class);

        $this->assertEquals(999, ItemType::firstWhere('slug', 'barrel')->price_usd);
        $this->assertSame(1, ItemType::where('slug', 'barrel')->count());
    }

    /**
     * @return array<string, array{string, ?string}>
     */
    public static function productNames(): array
    {
        return [
            'plain tv' => ['55 inch Samsung TV', 'tv-55'],
            'big tv' => ['75" TV', 'tv-75'],
            'barrel' => ['Blue Barrel', 'barrel'],
            'fridge' => ['Double door fridge', 'fridge'],
            'tote' => ['27 gallon tote', 'tote-27'],
            'suv' => ['Toyota RAV4', 'car-suv'],
            'bundle is not guessed' => ['couch(3) and 5 boxes', null],
            'nonsense is not guessed' => ['zzqx', null],
        ];
    }

    #[DataProvider('productNames')]
    public function test_product_names_find_their_type(string $name, ?string $slug): void
    {
        $this->assertSame($slug, ProductTypeMatcher::match($name));
    }

    /**
     * What the page adds to a form a visitor took a minute to fill in.
     *
     * @return array<string, string>
     */
    private function openedForm(): array
    {
        return [EnquirySpamFilter::OPENED_FIELD => Crypt::encryptString((string) now()->subMinute()->getTimestamp())];
    }
}
