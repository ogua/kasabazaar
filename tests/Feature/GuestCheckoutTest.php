<?php

use App\Livewire\Storefront\Auth\Register;
use App\Livewire\Storefront\Checkout;
use App\Livewire\Storefront\CheckoutCallback;
use App\Livewire\Storefront\GuestOrder;
use App\Models\User;
use App\Services\Kasabazaar\GuestCheckoutApi;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

const GUEST_TOKEN = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789AbCd';

beforeEach(function () {
    config(['services.kasabazaar.base_url' => 'https://kasabazaar.test/api/v1']);
});

function guestPurchase(array $group = [], array $order = []): array
{
    return ['success' => true, 'data' => array_merge([
        'id' => 'group-1',
        'order_group_number' => 'KG-0001',
        'payment_status' => 'pending',
        'total_ghs' => 10,
        'contact_email' => 'ama@example.com',
        'created_at' => '2026-12-01T10:00:00+00:00',
        'orders' => [array_merge([
            'id' => 'order-1',
            'order_number' => 'KM-0001',
            'status' => 'awaiting_payment',
            'payment_status' => 'pending',
            'vendor' => ['business_name' => 'Vendor One'],
            'items' => [['id' => 'i-1', 'product_name' => 'Kettle', 'quantity' => 1, 'unit_price_ghs' => 10, 'total_ghs' => 10]],
            'delivery_detail' => ['full_name' => 'Ama Mensah', 'phone' => '0241234567', 'street' => null, 'city' => 'Accra', 'region' => 'Greater Accra'],
            'subtotal_ghs' => 10,
            'shipping_fee_ghs' => 0,
            'discount_ghs' => 0,
            'tax_ghs' => 0,
            'total_ghs' => 10,
            'status_history' => [],
            'returns' => [],
            'created_at' => '2026-12-01T10:00:00+00:00',
        ], $order)],
    ], $group)];
}

/**
 * @param  array<string, mixed>  $responses  Path under marketplace/guest/ => response.
 */
function fakeGuestBackend(array $responses = []): void
{
    $fakes = [
        'kasabazaar.test/api/v1/marketplace/cart' => Http::response(['success' => true, 'data' => ['items' => [['id' => 'i-1', 'quantity' => 1, 'price_ghs' => 10, 'product' => ['name' => 'Kettle']]], 'subtotal_ghs' => 10, 'discount_ghs' => 0]]),
        'kasabazaar.test/api/v1/marketplace/guest/delivery-options' => Http::response(['success' => true, 'data' => ['total_items' => 1, 'methods' => []]]),
    ];

    foreach ($responses as $path => $response) {
        $fakes["kasabazaar.test/api/v1/marketplace/{$path}"] = $response;
    }

    Http::fake($fakes);
}

function fillGuestForm($component)
{
    return $component
        ->set('email', 'ama@example.com')
        ->set('full_name', 'Ama Mensah')
        ->set('phone', '0241234567')
        ->set('region', config('group.regions')[0])
        ->set('city', 'Accra');
}

function sentTo(string $suffix): int
{
    return collect(Http::recorded())->filter(fn ($pair) => str_ends_with($pair[0]->url(), $suffix))->count();
}

// ─── Checkout ─────────────────────────────────────────────────────────────────

it('opens checkout without an account', function () {
    fakeGuestBackend();

    $this->get(route('storefront.checkout'))
        ->assertOk()
        ->assertSee('Your details')
        ->assertSee('Have an account?');

    expect(sentTo('/marketplace/addresses'))->toBe(0);
});

it('asks a guest for valid contact and address details', function () {
    fakeGuestBackend();

    Livewire::test(Checkout::class)
        ->set('email', 'not-an-email')
        ->set('phone', 'abc')
        ->call('placeOrder')
        ->assertHasErrors(['email', 'phone', 'full_name', 'region', 'city']);

    expect(sentTo('/guest/checkout'))->toBe(0);
});

it('places a guest order and goes to the payment page', function () {
    fakeGuestBackend([
        'guest/checkout' => Http::response(['success' => true, 'data' => ['id' => 'group-1', 'guest_access_token' => GUEST_TOKEN]], 201),
        'guest/order/pay' => Http::response(['success' => true, 'data' => ['gateway' => 'paystack', 'authorization_url' => 'https://checkout.paystack.test/abc']]),
    ]);

    fillGuestForm(Livewire::test(Checkout::class))
        ->call('placeOrder')
        ->assertHasNoErrors()
        ->assertRedirect('https://checkout.paystack.test/abc');

    expect(session(GuestCheckoutApi::PAYING_KEY))->toBe(GUEST_TOKEN);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/guest/checkout')
        && $request->hasHeader('X-Guest-Session-Id')
        && $request['email'] === 'ama@example.com');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/guest/order/pay')
        && $request->hasHeader('X-Guest-Order-Token', GUEST_TOKEN));
});

it('retries only the payment after a guest order is placed', function () {
    fakeGuestBackend([
        'guest/checkout' => Http::response(['success' => true, 'data' => ['id' => 'group-1', 'guest_access_token' => GUEST_TOKEN]], 201),
        'guest/order/pay' => Http::sequence()
            ->push(['success' => false, 'message' => 'Gateway timeout.'], 502)
            ->push(['success' => true, 'data' => ['gateway' => 'paystack', 'authorization_url' => 'https://checkout.paystack.test/abc']]),
    ]);

    $component = fillGuestForm(Livewire::test(Checkout::class))
        ->call('placeOrder')
        ->assertSee('Retry payment')
        ->assertSee('the link we emailed to you')
        ->assertSee(route('storefront.guest-order', GUEST_TOKEN));

    $component->call('placeOrder')->assertRedirect('https://checkout.paystack.test/abc');

    expect(sentTo('/guest/checkout'))->toBe(1);
});

it('reloads checkout when the shopper signed in from another tab', function () {
    fakeGuestBackend();

    $component = fillGuestForm(Livewire::test(Checkout::class));
    $this->actingAs(User::factory()->create(['kasabazaar_token' => 'token-123']));

    $component->call('placeOrder')->assertRedirect(route('storefront.checkout'));

    expect(sentTo('/guest/checkout'))->toBe(0);
});

it('brings a shopper back to checkout after signing in', function () {
    fakeGuestBackend();

    Livewire::test(Checkout::class)->call('signIn')->assertRedirect(route('storefront.login'));

    expect(session('url.intended'))->toBe(route('storefront.checkout'));
});

it('stops repeated guest checkout attempts from one cart', function () {
    fakeGuestBackend(['guest/checkout' => Http::response(['success' => false, 'message' => 'Out of stock.'], 422)]);

    $component = fillGuestForm(Livewire::test(Checkout::class));

    foreach (range(1, 10) as $attempt) {
        $component->call('placeOrder')->assertSet('error', 'Out of stock.');
    }

    $component->call('placeOrder')->assertSet('error', 'Too many attempts. Please wait a few minutes and try again.');

    expect(sentTo('/guest/checkout'))->toBe(10);
});

// ─── Payment callback ─────────────────────────────────────────────────────────

function guestPaymentConfirmed(array $overrides = []): array
{
    return ['success' => true, 'data' => array_merge(['type' => 'order', 'order_group_id' => 'group-1', 'guest_access_token' => GUEST_TOKEN, 'order_active' => true], $overrides)];
}

it('confirms a guest payment even when the session was lost', function () {
    fakeGuestBackend(['guest/payments/verify/paystack' => Http::response(guestPaymentConfirmed())]);

    $this->get(route('storefront.checkout.callback', ['reference' => 'ref-1']))
        ->assertOk()
        ->assertSee('Payment Confirmed!')
        ->assertSee(route('storefront.guest-order', GUEST_TOKEN))
        ->assertDontSee('View My Orders');
});

it('confirms a guest payment when the payer is signed in', function () {
    $this->actingAs(User::factory()->create(['kasabazaar_token' => 'token-123']));
    fakeGuestBackend([
        'payments/verify/paystack' => Http::response(['success' => false, 'message' => 'Order not found.'], 404),
        'guest/payments/verify/paystack' => Http::response(guestPaymentConfirmed()),
    ]);

    $this->get(route('storefront.checkout.callback', ['reference' => 'ref-1']))
        ->assertOk()
        ->assertSee(route('storefront.guest-order', GUEST_TOKEN));
});

it('sends an account holder whose session expired to sign in and back', function () {
    fakeGuestBackend(['guest/payments/verify/paystack' => Http::response(['success' => false, 'message' => 'Not found.'], 404)]);

    $this->get(route('storefront.checkout.callback', ['reference' => 'ref-1']))->assertRedirect(route('storefront.login'));

    expect(session('url.intended'))->toBe(route('storefront.checkout.callback', ['reference' => 'ref-1']));
});

it('does not link an account payment to an abandoned guest order', function () {
    $this->actingAs(User::factory()->create(['kasabazaar_token' => 'token-123']));
    session()->put(GuestCheckoutApi::PAYING_KEY, GUEST_TOKEN);
    fakeGuestBackend([
        'guest/payments/verify/paystack' => Http::response(['success' => false, 'message' => 'Not found.'], 404),
        'payments/verify/paystack' => Http::response(['success' => false, 'message' => 'Payment declined.'], 422),
    ]);

    $this->get(route('storefront.checkout.callback', ['reference' => 'ref-1']))
        ->assertSee('Payment declined.')
        ->assertSee('My Orders')
        ->assertDontSee(GUEST_TOKEN);
});

it('links a failed guest payment back to the order', function () {
    session()->put(GuestCheckoutApi::PAYING_KEY, GUEST_TOKEN);
    fakeGuestBackend(['guest/payments/verify/paystack' => Http::response(['success' => false, 'message' => 'Payment was not completed.'], 422)]);

    $this->get(route('storefront.checkout.callback', ['reference' => 'ref-1']))
        ->assertSee('Payment Failed')
        ->assertSee(route('storefront.guest-order', GUEST_TOKEN));
});

it('tells a guest who paid too late that the money will be refunded', function () {
    fakeGuestBackend(['guest/payments/verify/paystack' => Http::response(guestPaymentConfirmed(['order_active' => false]))]);

    $this->get(route('storefront.checkout.callback', ['reference' => 'ref-1']))
        ->assertSee('Payment received too late')
        ->assertDontSee('Payment Confirmed!');
});

it('returns a guest to the order after paying the delivery cost', function () {
    fakeGuestBackend(['guest/payments/verify/paystack' => Http::response(guestPaymentConfirmed(['type' => 'delivery_fee']))]);

    $this->get(route('storefront.checkout.callback', ['reference' => 'ref-1']))->assertRedirect(route('storefront.guest-order', GUEST_TOKEN));
});

it('confirms a guest card payment made through Stripe', function () {
    fakeGuestBackend(['guest/payments/verify/stripe' => Http::response(guestPaymentConfirmed())]);

    Livewire::withQueryParams(['gateway' => 'stripe', 'client_secret' => 'cs_1', 'order_group_id' => 'group-1'])
        ->test(CheckoutCallback::class)
        ->assertSet('status', 'awaiting-stripe')
        ->dispatch('stripe-confirmed', paymentIntentId: 'pi_1')
        ->assertSet('status', 'success')
        ->assertSee(route('storefront.guest-order', GUEST_TOKEN));
});

// ─── Private order page ───────────────────────────────────────────────────────

it('shows a guest order and keeps its link private', function () {
    fakeGuestBackend(['guest/order' => Http::response(guestPurchase())]);

    $response = $this->get(route('storefront.guest-order', GUEST_TOKEN))
        ->assertOk()
        ->assertSee('KM-0001')
        ->assertSee('Payment not completed')
        ->assertSee('Kettle')
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow');

    expect($response->headers->get('Cache-Control'))->toContain('no-store');
    Http::assertSent(fn (Request $request) => $request->hasHeader('X-Guest-Order-Token', GUEST_TOKEN) && ! str_contains($request->url(), GUEST_TOKEN));
});

it('explains an unknown link, an outage and an expired order differently', function () {
    fakeGuestBackend(['guest/order' => Http::sequence()
        ->push(['success' => false, 'message' => 'Not found.'], 404)
        ->push(['success' => false, 'message' => 'Down.'], 503)
        ->push(guestPurchase(['payment_status' => 'failed'], ['status' => 'cancelled']))]);

    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])->assertSee('We could not open this order');
    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])->assertSee('We cannot load your order right now');
    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])
        ->assertSee('cancelled because it was not paid in time')
        ->assertDontSee('Complete payment');
});

it('lets a guest pay for the order and its delivery cost', function () {
    fakeGuestBackend([
        'guest/order' => Http::sequence()
            ->push(guestPurchase())
            ->push(guestPurchase(['payment_status' => 'paid'], ['status' => 'processing', 'delivery_method' => 'delivery', 'delivery_fee_status' => 'quoted', 'delivery_fee_ghs' => 45.5])),
        'guest/order/pay' => Http::response(['success' => true, 'data' => ['gateway' => 'paystack', 'authorization_url' => 'https://checkout.paystack.test/order']]),
        'guest/order/order-1/delivery-fee/pay' => Http::response(['success' => true, 'data' => ['gateway' => 'paystack', 'authorization_url' => 'https://checkout.paystack.test/fee', 'reference' => 'r']]),
    ]);

    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])->call('payNow')->assertRedirect('https://checkout.paystack.test/order');

    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])
        ->assertSee('45.50')
        ->assertSeeHtml('payDeliveryFee(&#039;order-1&#039;)')
        ->call('payDeliveryFee', 'order-1')
        ->assertRedirect('https://checkout.paystack.test/fee');
});

it('lets a guest request a return on a delivered order', function () {
    fakeGuestBackend([
        'guest/order' => Http::response(guestPurchase(['payment_status' => 'paid'], ['status' => 'delivered'])),
        'guest/order/order-1/returns' => Http::response(['success' => true, 'data' => []], 201),
    ]);

    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])
        ->call('openReturnForm', 'order-1')
        ->call('requestReturn')
        ->assertHasErrors('returnReason')
        ->set('returnReason', 'Arrived broken')
        ->call('requestReturn')
        ->assertHasNoErrors()
        ->assertSet('returnOrderId', null);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/order-1/returns') && $request['reason'] === 'Arrived broken');
});

// ─── Save to an account ───────────────────────────────────────────────────────

it('offers to save only a paid order', function () {
    fakeGuestBackend(['guest/order' => Http::sequence()->push(guestPurchase())->push(guestPurchase(['payment_status' => 'paid'], ['status' => 'paid']))]);

    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])->assertDontSee('Save this order to an account');
    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])->assertSee('Save this order to an account')->assertSee('Create account');
});

it('saves a paid order to the signed-in account', function () {
    $this->actingAs(User::factory()->create(['kasabazaar_token' => 'token-123']));
    fakeGuestBackend([
        'guest/order' => Http::response(guestPurchase(['payment_status' => 'paid'], ['status' => 'paid'])),
        'guest/order/claim' => Http::response(guestPurchase(['payment_status' => 'paid'])),
    ]);

    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])->call('saveToAccount')->assertRedirect(route('storefront.account.orders'));

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/claim')
        && $request->hasHeader('Authorization', 'Bearer token-123')
        && $request->hasHeader('X-Guest-Order-Token', GUEST_TOKEN));
});

it('returns a new shopper to the order after registering', function () {
    fakeGuestBackend([
        'guest/order' => Http::response(guestPurchase(['payment_status' => 'paid'], ['status' => 'paid'])),
    ]);
    Http::fake(['kasabazaar.test/api/v1/customer/auth/register' => Http::response(['success' => true, 'data' => ['token' => 'token-123', 'user' => ['id' => 'u-1', 'name' => 'Ama Mensah', 'email' => 'ama@example.com']]], 201)]);

    Livewire::test(GuestOrder::class, ['token' => GUEST_TOKEN])->call('signInToSave', true)->assertRedirect(route('storefront.register'));

    Livewire::test(Register::class)
        ->set('name', 'Ama Mensah')
        ->set('email', 'ama@example.com')
        ->set('phone', '0241234567')
        ->set('password', 'secret-pass')
        ->set('password_confirmation', 'secret-pass')
        ->call('submit')
        ->assertRedirect(route('storefront.guest-order', GUEST_TOKEN));
});

it('keeps private order links out of search engines', function () {
    $this->get('/robots.txt')->assertSee('Disallow: /guest-order');
});
