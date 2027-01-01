<?php

namespace App\Livewire\Storefront;

use App\Services\Kasabazaar\CheckoutApi;
use App\Services\Kasabazaar\GuestCheckoutApi;
use App\Services\Kasabazaar\KasabazaarApiException;
use App\Services\Kasabazaar\OrdersApi;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class CheckoutCallback extends Component
{
    private const DELIVERY_FEE_PAID = 'Payment received. Our delivery team will contact you to plan the delivery.';

    public string $status = 'verifying'; // verifying|awaiting-stripe|success|refunding|redirecting|failed

    public string $message = '';

    public ?string $orderGroupId = null;

    public ?string $stripeClientSecret = null;

    public array $placedOrders = [];

    /** Opens the guest's private order page, when this payment is for a guest order. */
    #[Locked]
    public ?string $guestOrderToken = null;

    public function mount(CheckoutApi $checkoutApi, OrdersApi $ordersApi): void
    {
        $reference = request()->query('reference') ?? request()->query('trxref');
        $gateway = request()->query('gateway');

        if ($reference) {
            $this->verifyPaystack($checkoutApi, $ordersApi, $reference);

            return;
        }

        // Stripe appends payment_intent when a payment method had to redirect
        // (e.g. a bank authentication page) and sends the shopper back here.
        if ($paymentIntentId = request()->query('payment_intent')) {
            $this->orderGroupId = request()->query('order_group_id');
            $this->confirmStripePayment($checkoutApi, $ordersApi, $paymentIntentId);

            return;
        }

        if ($gateway === 'stripe') {
            $this->stripeClientSecret = request()->query('client_secret');
            $this->orderGroupId = request()->query('order_group_id');
            $this->status = $this->stripeClientSecret ? 'awaiting-stripe' : 'failed';
            $this->guestOrderToken = session(GuestCheckoutApi::PAYING_KEY);

            return;
        }

        $this->status = 'failed';
        $this->message = 'No payment reference found.';
        $this->guestOrderToken = session(GuestCheckoutApi::PAYING_KEY);
    }

    #[On('stripe-confirmed')]
    public function confirmStripePayment(CheckoutApi $checkoutApi, OrdersApi $ordersApi, string $paymentIntentId): void
    {
        $this->confirmPayment(
            $ordersApi,
            fn () => $checkoutApi->verifyStripe($paymentIntentId),
            fn () => app(GuestCheckoutApi::class)->verifyStripe($paymentIntentId),
            ['payment_intent' => $paymentIntentId, 'order_group_id' => $this->orderGroupId],
        );
    }

    private function verifyPaystack(CheckoutApi $checkoutApi, OrdersApi $ordersApi, string $reference): void
    {
        $this->confirmPayment(
            $ordersApi,
            fn () => $checkoutApi->verifyPaystack($reference),
            fn () => app(GuestCheckoutApi::class)->verifyPaystack($reference),
            ['reference' => $reference],
        );
    }

    /**
     * Works out whether a guest or an account holder paid, then confirms it.
     * The session alone cannot tell: a gateway can return the shopper in
     * another browser, or after their account session has expired.
     *
     * @param  callable(): array<string, mixed>  $verifyAccount
     * @param  callable(): array<string, mixed>  $verifyGuest
     * @param  array<string, string|null>  $returnQuery  Brings the shopper back here after signing in.
     */
    private function confirmPayment(OrdersApi $ordersApi, callable $verifyAccount, callable $verifyGuest, array $returnQuery): void
    {
        $guestTried = false;

        if (Auth::guest() || session()->has(GuestCheckoutApi::PAYING_KEY)) {
            $guestTried = true;

            try {
                $this->confirmGuest($verifyGuest());

                return;
            } catch (KasabazaarApiException $e) {
                // 404: this payment is not for a guest order.
                if ($e->status !== 404) {
                    $this->fail($e);

                    return;
                }

                // A marker left by an earlier, abandoned guest checkout.
                session()->forget(GuestCheckoutApi::PAYING_KEY);
            }

            if (Auth::guest()) {
                session()->put('url.intended', route('storefront.checkout.callback', array_filter($returnQuery)));
                $this->redirect(route('storefront.login'), navigate: false);

                return;
            }
        }

        try {
            $this->confirmAccount($ordersApi, $verifyAccount());
            $accountFailure = null;
        } catch (KasabazaarApiException $e) {
            $accountFailure = $e;
        }

        // A guest order paid by someone who is signed in here: the account has no such order.
        if (! $guestTried && ($accountFailure || ($this->status === 'success' && $this->placedOrders === []))) {
            try {
                $this->confirmGuest($verifyGuest());

                return;
            } catch (KasabazaarApiException) {
                // Not a guest order; the account result stands.
            }
        }

        if ($accountFailure) {
            $this->fail($accountFailure);
        }
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function confirmAccount(OrdersApi $ordersApi, array $result): void
    {
        // Delivery cost payments share this callback with orders.
        if (($result['type'] ?? null) === 'delivery_fee') {
            session()->flash('delivery_fee_paid', self::DELIVERY_FEE_PAID);
            $this->status = 'redirecting';
            $this->redirect(route('storefront.account.orders.show', $result['order_id']), navigate: false);

            return;
        }

        // Membership dues share this callback with orders.
        if (($result['type'] ?? null) === 'membership') {
            session()->flash('membership_activated', 'Payment received. Your '.($result['plan'] ?? '').' membership is now active.');
            $this->status = 'redirecting';
            $this->redirect(route('storefront.membership'), navigate: false);

            return;
        }

        $this->status = 'success';
        $this->orderGroupId = $result['order_group_id'] ?? $this->orderGroupId;
        $this->loadPlacedOrders($ordersApi);
        $this->dispatch('cart-updated');
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function confirmGuest(array $result): void
    {
        session()->forget(GuestCheckoutApi::PAYING_KEY);
        $this->guestOrderToken = $result['guest_access_token'];

        if (($result['type'] ?? null) === 'delivery_fee') {
            session()->flash('delivery_fee_paid', self::DELIVERY_FEE_PAID);
            $this->status = 'redirecting';
            $this->redirect(route('storefront.guest-order', $this->guestOrderToken), navigate: false);

            return;
        }

        $this->status = ($result['order_active'] ?? true) ? 'success' : 'refunding';
        $this->orderGroupId = $result['order_group_id'] ?? $this->orderGroupId;
        $this->dispatch('cart-updated');
    }

    private function fail(KasabazaarApiException $e): void
    {
        $this->status = 'failed';
        $this->message = $e->getMessage();
        $this->guestOrderToken = session(GuestCheckoutApi::PAYING_KEY);
    }

    private function loadPlacedOrders(OrdersApi $ordersApi): void
    {
        if (! $this->orderGroupId) {
            return;
        }

        try {
            $this->placedOrders = $ordersApi->list(['order_group_id' => $this->orderGroupId])->data ?? [];
        } catch (KasabazaarApiException) {
            $this->placedOrders = [];
        }
    }

    public function render()
    {
        return view('livewire.storefront.checkout-callback')->layout('storefront.layouts.app', ['title' => 'Payment']);
    }
}
