<?php

namespace App\Livewire\Storefront;

use App\Livewire\Storefront\Concerns\StartsPayment;
use App\Services\Kasabazaar\CartApi;
use App\Services\Kasabazaar\CheckoutApi;
use App\Services\Kasabazaar\GuestCheckoutApi;
use App\Services\Kasabazaar\KasabazaarApiException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Checkout extends Component
{
    use StartsPayment;

    public array $cart = [];

    public array $addresses = [];

    public string $selectedAddressId = '';

    public string $notes = '';

    /** The buyer's choice: 'delivery', 'pickup' or 'kasarose_shipping'. Items held in the USA always go with KASAROSE. */
    public string $deliveryMethod = 'delivery';

    /** The pickup station chosen when the method is 'pickup'. */
    public string $pickupStationId = '';

    /** Which country's pickup stations are listed: 'Ghana' or 'USA'. */
    public string $pickupCountry = 'Ghana';

    /** Checking out without an account: contact and address are typed here, not picked from saved ones. */
    #[Locked]
    public bool $isGuest = false;

    public string $email = '';

    /** The private order link's token, once a guest order exists. */
    #[Locked]
    public ?string $guestOrderToken = null;

    /** @var array<int, array<string, mixed>> */
    public array $pickupStations = [];

    /** @var array{total_items?: int, methods?: array<int, array<string, mixed>>} */
    public array $deliveryOptions = [];

    public bool $whatsappOptIn = false;

    public string $error = '';

    /** Set once checkout has created the order, so a retry only restarts payment. */
    #[Locked]
    public ?string $orderGroupId = null;

    // New address form
    public bool $showNewAddressForm = false;

    public string $full_name = '';

    public string $phone = '';

    public string $region = '';

    public string $city = '';

    public string $street = '';

    public function mount(CartApi $cartApi, CheckoutApi $checkoutApi): void
    {
        $this->isGuest = Auth::guest();

        try {
            $this->cart = $cartApi->show();
            $this->addresses = $this->isGuest ? [] : $checkoutApi->addresses();
        } catch (KasabazaarApiException $e) {
            Log::warning('storefront.checkout: failed to load checkout data', ['message' => $e->getMessage()]);
            $this->error = 'We\'re having trouble loading your checkout right now. Please refresh or try again shortly.';
        }

        // Nothing to buy, or a line checkout would reject (sold out, delisted,
        // over stock): send the shopper back to the cart, which explains why.
        if (! $this->error && (empty($this->cart['items'] ?? []) || CartPage::problemsIn($this->cart))) {
            $this->redirect(route('storefront.cart'), navigate: false);

            return;
        }

        $default = collect($this->addresses)->firstWhere('is_default', true) ?? ($this->addresses[0] ?? null);
        $this->selectedAddressId = $default['id'] ?? '';
        $this->showNewAddressForm = ! $this->isGuest && empty($this->addresses);

        $this->loadDeliveryOptions($checkoutApi);

        if ($this->deliveryMethod === 'pickup') {
            $this->loadPickupStations($checkoutApi);
        }
    }

    public function updatedDeliveryMethod(CheckoutApi $checkoutApi): void
    {
        if ($this->deliveryMethod === 'pickup') {
            $this->loadPickupStations($checkoutApi);
        }
    }

    public function updatedPickupCountry(CheckoutApi $checkoutApi): void
    {
        $this->pickupStationId = '';
        $this->loadPickupStations($checkoutApi);
    }

    protected function loadPickupStations(CheckoutApi $checkoutApi): void
    {
        try {
            $this->pickupStations = $checkoutApi->pickupStations($this->pickupCountry);
        } catch (KasabazaarApiException $e) {
            Log::warning('storefront.checkout: failed to load pickup stations', ['message' => $e->getMessage()]);
            $this->pickupStations = [];
        }
    }

    public function updatedSelectedAddressId(): void
    {
        $this->loadDeliveryOptions(app(CheckoutApi::class));
    }

    /**
     * A failed lookup only hides the delivery cards: the backend still prices the order itself.
     */
    protected function loadDeliveryOptions(CheckoutApi $checkoutApi): void
    {
        $this->deliveryOptions = [];

        if (! $this->isGuest && ! $this->selectedAddressId) {
            return;
        }

        try {
            $this->deliveryOptions = $this->isGuest
                ? app(GuestCheckoutApi::class)->deliveryOptions()
                : $checkoutApi->deliveryOptions($this->selectedAddressId);
        } catch (KasabazaarApiException $e) {
            Log::warning('storefront.checkout: failed to load delivery options', ['message' => $e->getMessage()]);
        }

        $local = collect($this->deliveryOptions['methods'] ?? [])->where('selectable', true)->pluck('key');

        if ($local->isNotEmpty() && ! $local->contains($this->deliveryMethod)) {
            $this->deliveryMethod = $local->first();
        }
    }

    public function saveAddress(CheckoutApi $checkoutApi): void
    {
        $this->validate($this->addressRules());

        try {
            $address = $checkoutApi->createAddress([
                'full_name' => $this->full_name,
                'phone' => $this->phone,
                'country' => 'Ghana',
                'region' => $this->region,
                'city' => $this->city,
                'street' => $this->street,
                'is_default' => empty($this->addresses),
            ]);

            $this->addresses[] = $address;
            $this->selectedAddressId = $address['id'];
            $this->loadDeliveryOptions($checkoutApi);
            $this->showNewAddressForm = false;
            $this->error = '';
        } catch (KasabazaarApiException $e) {
            $this->error = $e->getMessage();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function addressRules(): array
    {
        return [
            'full_name' => 'required|string|max:255',
            'phone' => 'required|string|max:30',
            'region' => ['required', 'string', Rule::in(config('group.regions'))],
            'city' => 'required|string|max:100',
            'street' => 'nullable|string|max:255',
        ];
    }

    /**
     * To the sign-in page and back to checkout, where the guest cart has been
     * merged into the account.
     */
    public function signIn(): void
    {
        session()->put('url.intended', route('storefront.checkout'));

        $this->redirect(route('storefront.login'), navigate: false);
    }

    public function placeOrder(CheckoutApi $checkoutApi, GuestCheckoutApi $guestApi): void
    {
        // Signed in or out in another tab since this page opened: the cart and
        // the form no longer match, so start again from the current state.
        if (! $this->orderGroupId && $this->isGuest !== Auth::guest()) {
            $this->redirect(route('storefront.checkout'), navigate: false);

            return;
        }

        // Once the backend has turned the cart into an order, a retry only
        // restarts payment: checkout empties the cart, so a second checkout
        // call would fail with "cart is empty".
        if (! $this->orderGroupId) {
            if (empty($this->cart['items'] ?? [])) {
                $this->error = 'Your cart is empty. Add something before checking out.';

                return;
            }

            if (! in_array($this->deliveryMethod, ['delivery', 'pickup', 'kasarose_shipping'], true)) {
                $this->deliveryMethod = 'delivery';
            }

            if ($this->deliveryMethod === 'pickup' && ! $this->pickupStationId) {
                $this->error = 'Please choose the pickup station where you will collect your order.';

                return;
            }

            if (! $this->isGuest && ! $this->selectedAddressId) {
                $this->error = 'Please select or add a delivery address.';

                return;
            }

            try {
                $orderGroup = $this->isGuest ? $this->placeGuestOrder($guestApi) : $checkoutApi->checkout($this->selectedAddressId, $this->notes, $this->whatsappOptIn, $this->deliveryMethod, $this->deliveryMethod === 'pickup' ? $this->pickupStationId : null);
            } catch (KasabazaarApiException $e) {
                $this->error = $e->getMessage();

                return;
            }

            if ($orderGroup === null) {
                return;
            }

            $this->orderGroupId = $orderGroup['id'];
            $this->guestOrderToken = $orderGroup['guest_access_token'] ?? null;
            $this->dispatch('cart-updated');
        }

        try {
            if ($this->guestOrderToken) {
                session()->put(GuestCheckoutApi::PAYING_KEY, $this->guestOrderToken);
                $failure = $this->handOffPayment($guestApi->initiatePayment($this->guestOrderToken), $this->orderGroupId);
            } else {
                $failure = $this->startPayment($checkoutApi, $this->orderGroupId);
            }
        } catch (KasabazaarApiException $e) {
            $failure = $e->getMessage();
        }

        if ($failure) {
            $this->error = 'Your order is saved, but we could not start payment: '.$failure.' Press "Retry payment" to try again, or pay later from '.($this->guestOrderToken ? 'the link we emailed to you.' : 'My Orders.');
        }
    }

    /**
     * Returns null when the shopper has to wait. Limits are mainly per cart:
     * mobile networks put many real shoppers behind one IP address, so the IP
     * limit is only a ceiling on abuse.
     *
     * @return array<string, mixed>|null
     */
    private function placeGuestOrder(GuestCheckoutApi $guestApi): ?array
    {
        $this->validate(
            // The backend applies the same phone pattern to guests.
            array_merge($this->addressRules(), [
                'email' => 'required|email|max:255',
                'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s\-()]{7,20}$/'],
                'notes' => 'nullable|string|max:500',
            ]),
            ['phone.regex' => 'Please enter a valid phone number.'],
        );

        $limits = ['guest-checkout:cart:'.CartApi::guestToken() => [10, 600], 'guest-checkout:ip:'.request()->ip() => [100, 3600]];

        foreach ($limits as $key => [$attempts, $seconds]) {
            if (RateLimiter::tooManyAttempts($key, $attempts)) {
                $this->error = 'Too many attempts. Please wait a few minutes and try again.';

                return null;
            }

            RateLimiter::hit($key, $seconds);
        }

        return $guestApi->checkout([
            'email' => $this->email,
            'full_name' => $this->full_name,
            'phone' => $this->phone,
            'country' => 'Ghana',
            'region' => $this->region,
            'city' => $this->city,
            'street' => $this->street,
            'notes' => $this->notes,
            'whatsapp_opt_in' => $this->whatsappOptIn,
            'delivery_method' => $this->deliveryMethod,
            'pickup_station_id' => $this->deliveryMethod === 'pickup' ? $this->pickupStationId : null,
        ]);
    }

    public function render()
    {
        return view('livewire.storefront.checkout')->layout('storefront.layouts.app', ['title' => 'Checkout']);
    }
}
