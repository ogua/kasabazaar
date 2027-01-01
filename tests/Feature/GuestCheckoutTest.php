<?php

namespace Tests\Feature;

use App\Enums\EcommerceOrderPaymentStatus;
use App\Enums\EcommerceOrderStatus;
use App\Filament\Resources\EcommerceOrderResource\Pages\ListEcommerceOrders;
use App\Filament\Resources\EcommerceOrderResource\Pages\ViewEcommerceOrder;
use App\Filament\Resources\UserResource;
use App\Jobs\ProcessPaystackWebhookJob;
use App\Models\Activity;
use App\Models\Branch;
use App\Models\Client;
use App\Models\DeliveryAddress;
use App\Models\EcommerceCart;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderGroup;
use App\Models\EcommerceOrderStatusHistory;
use App\Models\EcommerceProduct;
use App\Models\PickupStation;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorWallet;
use App\Notifications\Channels\SmsChannel;
use App\Notifications\Ecommerce\DeliveryFeeQuoted;
use App\Notifications\Ecommerce\EcommerceOrderCancelled;
use App\Notifications\Ecommerce\EcommerceOrderPaymentConfirmed;
use App\Notifications\Ecommerce\EcommerceOrderPlaced;
use App\Notifications\Ecommerce\OrderUpdate;
use App\Notifications\Ecommerce\VendorNewOrderReceived;
use App\Services\DeliveryFeeService;
use App\Services\EcommerceOrderService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\WebhookClient\Models\WebhookCall;
use Tests\TestCase;

class GuestCheckoutTest extends TestCase
{
    use DatabaseTransactions;

    private const API = '/api/v1/marketplace/guest/';

    private string $cartToken;

    /** @var array<string, array{amount: int, currency: string, metadata: array<string, mixed>}> */
    private array $paystack = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->cartToken = (string) Str::uuid();
        config(['ecommerce.checkout_callback_urls.web' => 'http://kmarket.test:7000/checkout/callback']);
        Notification::fake();

        Http::fake([
            '*/transaction/initialize' => fn ($request) => Http::response(['status' => true, 'data' => [
                'authorization_url' => 'https://checkout.paystack.test/x', 'reference' => 'ref-'.Str::random(8), 'access_code' => 'a',
            ]]),
            '*/transaction/verify/*' => function ($request) {
                $transaction = $this->paystack[Str::afterLast($request->url(), '/')] ?? null;

                return Http::response(['status' => (bool) $transaction, 'data' => $transaction ? ['status' => 'success'] + $transaction : ['status' => 'failed']]);
            },
        ]);
    }

    private function makeVendor(float $commission = 10): Vendor
    {
        $owner = User::create(['name' => 'Vendor Owner', 'email' => 'vendor-'.uniqid().'@example.com', 'phone' => '0201112222', 'password' => bcrypt('password'), 'role' => 'vendor', 'status' => 'active']);
        $vendor = Vendor::create(['user_id' => $owner->id, 'business_name' => 'Vendor '.uniqid(), 'commission_rate' => $commission, 'status' => 'active', 'approved_at' => now()]);
        $owner->update(['vendor_id' => $vendor->id]);
        VendorWallet::create(['vendor_id' => $vendor->id]);

        return $vendor;
    }

    private function makeProduct(Vendor $vendor, float $price = 100, int $stock = 10): EcommerceProduct
    {
        return EcommerceProduct::create(['vendor_id' => $vendor->id, 'name' => 'Product '.uniqid(), 'price_ghs' => $price, 'stock' => $stock, 'is_active' => true]);
    }

    private function makeCustomer(?string $email = null): User
    {
        $branch = Branch::create(['name' => 'B', 'country' => 'Ghana', 'state' => 'Greater Accra', 'address' => '1', 'email' => uniqid().'@example.com', 'phone' => '0200000000', 'slug' => 'b-'.uniqid()]);
        $email ??= 'customer-'.uniqid().'@example.com';
        $client = Client::create(['branch_id' => $branch->id, 'name' => 'Ama', 'email' => $email]);

        return User::create(['name' => 'Ama', 'email' => $email, 'password' => bcrypt('password'), 'client_id' => $client->id, 'branch_id' => $branch->id, 'role' => 'customer', 'status' => 'active']);
    }

    private function fillCart(EcommerceProduct $product, int $quantity = 1): void
    {
        $this->withHeader('X-Guest-Session-Id', $this->cartToken)
            ->postJson('/api/v1/marketplace/cart/items', ['product_id' => $product->id, 'quantity' => $quantity])
            ->assertOk();
    }

    private function placeOrder(array $overrides = []): TestResponse
    {
        return $this->withHeader('X-Guest-Session-Id', $this->cartToken)->postJson(self::API.'checkout', array_merge([
            'email' => 'kofi@example.com',
            'full_name' => 'Kofi Guest',
            'phone' => '0244123456',
            'country' => 'Ghana',
            'region' => 'Greater Accra',
            'city' => 'Accra',
        ], $overrides));
    }

    /** One guest purchase, unpaid, from a single vendor. */
    private function guestGroup(?EcommerceProduct $product = null, int $quantity = 1): EcommerceOrderGroup
    {
        $this->fillCart($product ?? $this->makeProduct($this->makeVendor()), $quantity);

        return EcommerceOrderGroup::findOrFail($this->placeOrder()->assertCreated()->json('data.id'));
    }

    private function asGuest(EcommerceOrderGroup $group): static
    {
        return $this->withHeader('X-Guest-Order-Token', $group->guest_access_token);
    }

    private function paystackPaid(EcommerceOrderGroup $group, ?float $amount = null, string $currency = 'GHS'): string
    {
        $reference = 'paid-'.Str::random(8);
        $this->paystack[$reference] = ['amount' => (int) round(($amount ?? (float) $group->total_ghs) * 100), 'currency' => $currency, 'metadata' => ['type' => 'ecommerce_order_group', 'order_group_id' => $group->id]];

        return $reference;
    }

    private function verify(string $reference): TestResponse
    {
        return $this->postJson(self::API.'payments/verify/paystack', ['reference' => $reference]);
    }

    private function webhook(string $reference, array $metadata): void
    {
        $call = WebhookCall::create(['name' => 'paystack', 'url' => 'https://x.test', 'headers' => [], 'payload' => ['event' => 'charge.success', 'data' => ['reference' => $reference, 'metadata' => $metadata]]]);
        app()->call([new ProcessPaystackWebhookJob($call), 'handle']);
    }

    public function test_a_guest_places_a_multi_vendor_order_without_an_account(): void
    {
        $first = $this->makeProduct($this->makeVendor(), 100);
        $second = $this->makeProduct($this->makeVendor(), 50);
        $this->fillCart($first, 2);
        $this->fillCart($second);

        $this->withHeader('X-Guest-Session-Id', $this->cartToken)->getJson(self::API.'delivery-options')
            ->assertOk()->assertJsonPath('data.total_items', 2);

        $response = $this->placeOrder(['whatsapp_opt_in' => true])->assertCreated()->assertJsonCount(2, 'data.orders')->assertJsonPath('data.subtotal_ghs', '250.00');

        $group = EcommerceOrderGroup::findOrFail($response->json('data.id'));
        $this->assertSame($group->guest_access_token, $response->json('data.guest_access_token'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{40}$/', $group->guest_access_token);
        $this->assertSame(8, $first->fresh()->stock);
        $this->assertSame(9, $second->fresh()->stock);
        $this->assertSame(0, EcommerceCart::where('session_id', $this->cartToken)->first()->items()->count());

        $guest = $group->user;
        $this->assertTrue($guest->is_guest);
        $this->assertTrue($guest->hasWhatsappConsent());
        $this->assertSame('kofi@example.com', $guest->contactEmail());
        $this->assertSame('kofi@example.com', $guest->routeNotificationFor('mail'));
        $this->assertSame('kofi@example.com', $group->orders->first()->deliveryDetail->email);
    }

    public function test_repeating_a_checkout_returns_the_same_order(): void
    {
        $product = $this->makeProduct($this->makeVendor());
        $this->fillCart($product);

        $first = $this->placeOrder()->assertCreated();
        $retry = $this->placeOrder()->assertCreated();

        $this->assertSame($first->json('data.id'), $retry->json('data.id'));
        $this->assertSame(9, $product->fresh()->stock);

        // A new basket is a new order, never the old unpaid one.
        $this->fillCart($product);
        $this->assertNotSame($first->json('data.id'), $this->placeOrder()->assertCreated()->json('data.id'));
    }

    public function test_an_empty_cart_or_missing_details_are_refused(): void
    {
        $this->placeOrder()->assertStatus(422)->assertJsonPath('message', 'Your cart is empty.');
        $this->placeOrder(['email' => 'nope', 'phone' => 'abc'])->assertJsonValidationErrors(['email', 'phone']);
        $this->flushHeaders()->postJson(self::API.'checkout')->assertStatus(422);
    }

    public function test_sold_out_stock_leaves_no_order_or_guest_behind(): void
    {
        $product = $this->makeProduct($this->makeVendor(), 100, 2);
        $this->fillCart($product, 2);
        $product->update(['stock' => 1]);
        $guests = User::where('is_guest', true)->count();

        $this->placeOrder()->assertStatus(422);

        $this->assertSame($guests, User::where('is_guest', true)->count());
        $this->assertSame(1, $product->fresh()->stock);
    }

    public function test_using_an_account_holders_email_does_not_touch_their_account(): void
    {
        $customer = $this->makeCustomer('owner-'.uniqid().'@example.com');
        $this->fillCart($this->makeProduct($this->makeVendor()));

        $group = EcommerceOrderGroup::findOrFail($this->placeOrder(['email' => $customer->email])->assertCreated()->json('data.id'));

        $this->assertNotSame($customer->id, $group->user_id);
        $this->assertSame(0, EcommerceOrder::where('user_id', $customer->id)->count());
        $this->assertSame(0, DeliveryAddress::where('user_id', $customer->id)->count());
    }

    public function test_a_guest_record_cannot_sign_in_and_does_not_block_registration(): void
    {
        $email = 'later-'.uniqid().'@example.com';
        $this->fillCart($this->makeProduct($this->makeVendor()));
        $group = EcommerceOrderGroup::findOrFail($this->placeOrder(['email' => $email])->json('data.id'));

        $this->postJson('/api/v1/customer/auth/login', ['email' => $group->user->email, 'password' => 'password'])->assertStatus(401);
        $this->postJson('/api/v1/customer/auth/login', ['email' => $email, 'password' => 'password'])->assertStatus(401);

        $this->makeCustomer();
        $this->postJson('/api/v1/customer/auth/register', ['name' => 'Kofi', 'email' => $email, 'password' => 'password1', 'password_confirmation' => 'password1'])->assertCreated();
    }

    public function test_nobody_is_texted_and_the_vendor_is_not_alerted_until_the_order_is_paid(): void
    {
        $vendor = $this->makeVendor();
        $group = $this->guestGroup($this->makeProduct($vendor));
        $url = 'http://kmarket.test:7000/guest-order/'.$group->guest_access_token;

        Notification::assertSentTo($group->user, EcommerceOrderPlaced::class, fn ($n, array $channels) => $channels === ['mail'] && $n->toMail($group->user)->actionUrl === $url);
        Notification::assertNotSentTo($vendor->user, VendorNewOrderReceived::class);

        $this->verify($this->paystackPaid($group))->assertOk()->assertJsonPath('data.guest_access_token', $group->guest_access_token)->assertJsonPath('data.order_active', true);

        Notification::assertSentTo($group->user, EcommerceOrderPaymentConfirmed::class, fn ($n, array $channels) => in_array(SmsChannel::class, $channels, true) && str_contains($n->toSms($group->user), $url));
        Notification::assertSentTo($vendor->user, VendorNewOrderReceived::class, fn ($n) => str_contains($n->toSms($vendor->user), 'paid and ready'));
    }

    public function test_vendors_and_staff_see_the_guests_real_email(): void
    {
        $vendor = $this->makeVendor();
        $group = $this->guestGroup($this->makeProduct($vendor));
        $token = $vendor->user->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/marketplace/vendor/orders')->assertOk()
            ->assertJsonPath('data.0.user.email', 'kofi@example.com')->assertJsonPath('data.0.user.is_guest', true);
        $this->withToken($token)->getJson('/api/v1/marketplace/vendor/orders/'.$group->orders->first()->id)->assertOk()
            ->assertJsonPath('data.user.email', 'kofi@example.com');
    }

    public function test_the_private_link_opens_only_its_own_purchase(): void
    {
        $mine = $this->guestGroup();
        $this->cartToken = (string) Str::uuid();
        $other = $this->guestGroup();

        $this->asGuest($mine)->getJson(self::API.'order')->assertOk()->assertJsonPath('data.id', $mine->id)->assertJsonPath('data.contact_email', 'kofi@example.com')->assertJsonMissingPath('data.guest_access_token');
        $this->asGuest($mine)->postJson(self::API.'order/'.$other->orders->first()->id.'/delivery-fee/pay')->assertNotFound();
        $this->withHeader('X-Guest-Order-Token', 'wrong')->getJson(self::API.'order')->assertNotFound();
        $this->flushHeaders()->getJson(self::API.'order')->assertNotFound();
    }

    public function test_the_private_link_token_never_reaches_the_audit_trail(): void
    {
        $group = $this->guestGroup();
        $this->asGuest($group)->getJson(self::API.'order')->assertOk();
        $this->verify($this->paystackPaid($group))->assertOk();

        $this->assertTrue(Activity::where('subject_id', $group->id)->exists());
        $this->assertFalse(Activity::where('properties', 'like', "%{$group->guest_access_token}%")->exists());
    }

    public function test_payment_starts_with_the_guests_real_email(): void
    {
        $group = $this->guestGroup();

        $this->asGuest($group)->postJson(self::API.'order/pay')->assertOk()->assertJsonPath('data.gateway', 'paystack')->assertJsonPath('data.authorization_url', 'https://checkout.paystack.test/x');

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/transaction/initialize') && $request['email'] === 'kofi@example.com');
    }

    /** @return array<string, array{0: float, 1: string}> */
    public static function wrongPayments(): array
    {
        return ['too little' => [0.01, 'GHS'], 'wrong currency' => [100000, 'NGN']];
    }

    #[DataProvider('wrongPayments')]
    public function test_a_payment_that_does_not_cover_the_order_is_rejected(float $amount, string $currency): void
    {
        $group = $this->guestGroup();

        $this->verify($this->paystackPaid($group, $amount, $currency))->assertStatus(422);

        $this->assertSame(EcommerceOrderPaymentStatus::Pending, $group->fresh()->payment_status);
    }

    public function test_the_callback_and_webhook_credit_the_vendor_once(): void
    {
        $vendor = $this->makeVendor(10);
        $group = $this->guestGroup($this->makeProduct($vendor, 100));
        $reference = $this->paystackPaid($group);

        $this->verify($reference)->assertOk();
        $this->webhook($reference, $this->paystack[$reference]['metadata']);
        $this->verify($reference)->assertOk();

        $this->assertEquals(round((float) $group->total_ghs * 0.9, 2), (float) $vendor->wallet->fresh()->pending_balance_ghs);
        Notification::assertSentToTimes($group->user, EcommerceOrderPaymentConfirmed::class, 1);
    }

    public function test_an_order_cancelled_before_payment_is_not_charged_or_revived(): void
    {
        $this->fillCart($this->makeProduct($this->makeVendor(), 100));
        $this->fillCart($this->makeProduct($this->makeVendor(), 50));
        $group = EcommerceOrderGroup::findOrFail($this->placeOrder()->json('data.id'));
        [$cancelled, $kept] = $group->orders->sortByDesc('subtotal_ghs')->values()->all();

        $cancelled->update(['status' => EcommerceOrderStatus::Cancelled->value]);
        $this->assertSame((float) $kept->total_ghs, (float) $group->fresh()->total_ghs);

        $this->verify($this->paystackPaid($group->fresh()))->assertOk();
        $this->assertSame(EcommerceOrderStatus::Cancelled, $cancelled->fresh()->status);
        $this->assertSame(EcommerceOrderStatus::Paid, $kept->fresh()->status);
    }

    public function test_a_purchase_with_every_order_cancelled_cannot_be_paid(): void
    {
        $group = $this->guestGroup();
        $group->orders->first()->update(['status' => EcommerceOrderStatus::Cancelled->value]);

        $this->asGuest($group)->postJson(self::API.'order/pay')->assertStatus(422);
    }

    public function test_the_guest_pays_the_quoted_delivery_cost_from_the_link(): void
    {
        $group = $this->guestGroup();
        $this->verify($this->paystackPaid($group))->assertOk();
        $order = $group->orders()->first();
        $staff = $this->makeCustomer();

        app(DeliveryFeeService::class)->quote($order, 35, $staff);
        Notification::assertSentTo($group->user, DeliveryFeeQuoted::class, fn ($n) => str_contains($n->toSms($group->user), '/guest-order/'.$group->guest_access_token));

        $this->asGuest($group)->postJson(self::API."order/{$order->id}/delivery-fee/pay")->assertOk();
        $this->paystack['fee-1'] = ['amount' => 3500, 'currency' => 'GHS', 'metadata' => ['type' => 'delivery_fee', 'order_id' => $order->id]];
        $this->verify('fee-1')->assertOk()->assertJsonPath('data.type', 'delivery_fee')->assertJsonPath('data.guest_access_token', $group->guest_access_token);

        $this->assertSame(DeliveryFeeService::PAID, $order->fresh()->delivery_fee_status);
    }

    public function test_the_webhook_alone_confirms_a_delivery_payment(): void
    {
        $group = $this->guestGroup();
        $order = $group->orders->first();
        app(DeliveryFeeService::class)->quote($order, 35, $this->makeCustomer());
        $this->paystack['fee-2'] = ['amount' => 3500, 'currency' => 'GHS', 'metadata' => ['type' => 'delivery_fee', 'order_id' => $order->id]];

        $this->webhook('fee-2', $this->paystack['fee-2']['metadata']);

        $this->assertSame(DeliveryFeeService::PAID, $order->fresh()->delivery_fee_status);
    }

    public function test_guest_verification_does_not_answer_for_account_orders(): void
    {
        $group = EcommerceOrderGroup::create(['user_id' => $this->makeCustomer()->id, 'subtotal_ghs' => 10, 'total_ghs' => 10, 'payment_status' => 'pending']);

        $this->verify($this->paystackPaid($group))->assertNotFound();
        $this->assertSame(EcommerceOrderPaymentStatus::Pending, $group->fresh()->payment_status);
    }

    public function test_unpaid_guest_orders_expire_once_and_return_their_stock(): void
    {
        $product = $this->makeProduct($this->makeVendor(), 100, 10);
        $group = $this->guestGroup($product, 3);

        $this->travel(23)->hours();
        $this->artisan('app:expire-unpaid-guest-orders')->assertSuccessful();
        $this->assertSame(7, $product->fresh()->stock);

        $this->travel(2)->hours();
        $this->artisan('app:expire-unpaid-guest-orders')->assertSuccessful();
        $this->artisan('app:expire-unpaid-guest-orders')->assertSuccessful();

        $this->assertSame(10, $product->fresh()->stock);
        $this->assertSame(EcommerceOrderStatus::Cancelled, $group->orders()->first()->status);
        $this->assertSame(EcommerceOrderPaymentStatus::Failed, $group->fresh()->payment_status);
        Notification::assertSentTo($group->user, EcommerceOrderCancelled::class, fn ($n, array $channels) => $channels === ['mail']);
        $this->asGuest($group)->postJson(self::API.'order/pay')->assertStatus(422);
    }

    public function test_expiry_leaves_paid_and_account_orders_alone(): void
    {
        $paid = $this->guestGroup();
        $this->verify($this->paystackPaid($paid))->assertOk();
        $account = EcommerceOrderGroup::create(['user_id' => $this->makeCustomer()->id, 'subtotal_ghs' => 10, 'total_ghs' => 10, 'payment_status' => 'pending']);

        $this->travel(3)->days();
        $this->artisan('app:expire-unpaid-guest-orders')->assertSuccessful();

        $this->assertSame(EcommerceOrderPaymentStatus::Paid, $paid->fresh()->payment_status);
        $this->assertSame(EcommerceOrderPaymentStatus::Pending, $account->fresh()->payment_status);
    }

    public function test_a_late_payment_reinstates_the_order_when_stock_is_still_there(): void
    {
        $product = $this->makeProduct($this->makeVendor(), 100, 3);
        $group = $this->guestGroup($product, 3);
        $this->travel(25)->hours();
        $this->artisan('app:expire-unpaid-guest-orders');

        $this->verify($this->paystackPaid($group))->assertOk()->assertJsonPath('data.order_active', true);

        $this->assertSame(0, $product->fresh()->stock);
        $this->assertSame(EcommerceOrderStatus::Paid, $group->orders()->first()->status);
    }

    public function test_a_late_payment_is_flagged_for_refund_when_the_stock_is_gone(): void
    {
        $vendor = $this->makeVendor();
        $product = $this->makeProduct($vendor, 100, 3);
        $group = $this->guestGroup($product, 3);
        $this->travel(25)->hours();
        $this->artisan('app:expire-unpaid-guest-orders');
        $product->update(['stock' => 2]);

        $this->verify($this->paystackPaid($group))->assertOk()->assertJsonPath('data.order_active', false);

        $this->assertSame(2, $product->fresh()->stock);
        $this->assertSame(EcommerceOrderStatus::Cancelled, $group->orders()->first()->status);
        $this->assertEquals(0, (float) $vendor->wallet->fresh()->pending_balance_ghs);
        $this->assertTrue(Activity::where('event', 'paid_after_cancellation')->where('subject_id', $group->id)->where('risk', Activity::RISK_HIGH)->exists());
        Notification::assertSentTo($group->user, OrderUpdate::class);
    }

    public function test_a_guest_can_ask_for_a_return_after_delivery(): void
    {
        $group = $this->guestGroup();
        $order = $group->orders->first();

        $this->asGuest($group)->postJson(self::API."order/{$order->id}/returns", ['reason' => 'Damaged'])->assertStatus(422);

        $order->update(['status' => EcommerceOrderStatus::Delivered->value]);
        EcommerceOrderStatusHistory::create(['order_id' => $order->id, 'status' => EcommerceOrderStatus::Delivered->value]);

        $this->asGuest($group)->postJson(self::API."order/{$order->id}/returns", ['reason' => 'Damaged'])->assertCreated();
        $this->asGuest($group)->getJson(self::API.'order')->assertJsonPath('data.orders.0.returns.0.reason', 'Damaged');
    }

    public function test_a_paid_order_can_be_saved_to_an_account(): void
    {
        $group = $this->guestGroup();
        $guest = $group->user;
        $link = $group->guest_access_token;
        $customer = $this->makeCustomer();
        $bearer = $customer->createToken('t')->plainTextToken;

        $this->asGuest($group)->postJson(self::API.'order/claim')->assertUnauthorized();
        $this->asGuest($group)->withToken($bearer)->postJson(self::API.'order/claim')->assertStatus(422);

        $this->verify($this->paystackPaid($group))->assertOk();
        $this->asGuest($group)->withToken($bearer)->postJson(self::API.'order/claim')->assertOk();

        $this->assertSame($customer->id, $group->fresh()->user_id);
        $this->withToken($bearer)->getJson('/api/v1/marketplace/orders')->assertJsonPath('data.0.id', $group->orders->first()->id);
        $this->withHeader('X-Guest-Order-Token', $link)->getJson(self::API.'order')->assertNotFound();
        $this->assertNull($guest->fresh()->guest_email);
        $this->assertStringContainsString('/account/orders/', $group->orders()->first()->customerUrl());
    }

    public function test_a_clashing_order_number_is_retried(): void
    {
        $calls = 0;
        $number = EcommerceOrderGroup::create(['user_id' => $this->makeCustomer()->id, 'subtotal_ghs' => 1, 'total_ghs' => 1, 'payment_status' => 'pending'])->order_group_number;

        $result = app(EcommerceOrderService::class)->retryOnNumberClash(function () use (&$calls, $number) {
            return EcommerceOrderGroup::create(['user_id' => $this->makeCustomer()->id, 'subtotal_ghs' => 1, 'total_ghs' => 1, 'payment_status' => 'pending'] + (++$calls === 1 ? ['order_group_number' => $number] : []));
        });

        $this->assertSame(2, $calls);
        $this->assertNotSame($number, $result->order_group_number);
    }

    public function test_a_guest_can_choose_a_pickup_station(): void
    {
        $this->fillCart($this->makeProduct($this->makeVendor()));
        $this->placeOrder(['delivery_method' => 'pickup'])->assertJsonValidationErrors('pickup_station_id');

        $station = PickupStation::create(['name' => 'Accra', 'country' => 'Ghana', 'city' => 'Accra', 'address' => '1 Ring Road', 'is_active' => true, 'is_pickup_point' => true]);
        $this->placeOrder(['delivery_method' => 'pickup', 'pickup_station_id' => $station->id])->assertCreated()->assertJsonPath('data.orders.0.delivery_method', 'pickup');
    }

    public function test_staff_see_a_guest_order_with_the_real_email_and_no_guest_among_users(): void
    {
        $group = $this->guestGroup();
        $order = $group->orders()->firstOrFail();

        $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        foreach (['ecommerce::order', 'user'] as $resource) {
            foreach (['view_any', 'view'] as $ability) {
                $role->givePermissionTo(Permission::firstOrCreate(['name' => "{$ability}_{$resource}", 'guard_name' => 'web']));
            }
        }

        $admin = $this->makeCustomer();
        $admin->update(['role' => 'admin']);
        $admin->assignRole($role);
        $admin->branches()->attach($admin->branch_id);
        $this->actingAs($admin);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant(Branch::find($admin->branch_id));

        Livewire::test(ListEcommerceOrders::class)
            ->searchTable('kofi@example.com')
            ->assertCanSeeTableRecords([$order])
            ->assertSee('Guest');

        Livewire::test(ViewEcommerceOrder::class, ['record' => $order->id])
            ->assertSee('Guest checkout (no account)')
            ->assertSee('kofi@example.com')
            ->assertDontSee('@guest.invalid');

        $this->assertFalse(UserResource::getEloquentQuery()->whereKey($group->user_id)->exists());
    }

    public function test_checkout_still_works_after_an_earlier_order_from_today_is_permanently_deleted(): void
    {
        $first = $this->guestGroup();
        $this->cartToken = 'cart-'.Str::random(30);
        $second = $this->guestGroup();
        $first->orders()->withTrashed()->get()->each->forceDelete();
        $first->forceDelete();

        $this->cartToken = 'cart-'.Str::random(30);
        $third = $this->guestGroup();

        $this->assertGreaterThan($second->order_group_number, $third->order_group_number);
    }
}
