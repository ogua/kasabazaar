<?php

namespace App\Livewire\Storefront;

use App\Livewire\Storefront\Concerns\ChecksReturnEligibility;
use App\Livewire\Storefront\Concerns\StartsPayment;
use App\Services\Kasabazaar\GuestCheckoutApi;
use App\Services\Kasabazaar\KasabazaarApiException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * A guest's purchase, opened from the private link we email and text them. It
 * is the guest's stand-in for My Orders: pay, pay the delivery cost, follow
 * each vendor's order and ask for a return.
 */
class GuestOrder extends Component
{
    use ChecksReturnEligibility, StartsPayment;

    #[Locked]
    public string $token = '';

    /** @var array<string, mixed> */
    #[Locked]
    public array $purchase = [];

    public bool $notFound = false;

    public bool $unavailable = false;

    public string $error = '';

    /** The order whose return form is open. */
    public ?string $returnOrderId = null;

    public string $returnReason = '';

    public string $returnDetails = '';

    public function mount(string $token, GuestCheckoutApi $guestApi): void
    {
        $this->token = $token;

        try {
            $this->purchase = $guestApi->show($token);
        } catch (KasabazaarApiException $e) {
            // The token is a credential: never log it.
            Log::warning('storefront.guest-order: failed to load', ['status' => $e->status, 'message' => $e->getMessage()]);
            $this->notFound = $e->status === 404;
            $this->unavailable = ! $this->notFound;
        }
    }

    public function awaitingPayment(): bool
    {
        return ($this->purchase['payment_status'] ?? null) === 'pending' && (float) ($this->purchase['total_ghs'] ?? 0) > 0;
    }

    public function isPaid(): bool
    {
        return ($this->purchase['payment_status'] ?? null) === 'paid';
    }

    public function payNow(GuestCheckoutApi $guestApi): void
    {
        if (! $this->awaitingPayment()) {
            return;
        }

        $this->error = '';

        try {
            $payment = $guestApi->initiatePayment($this->token);
            session()->put(GuestCheckoutApi::PAYING_KEY, $this->token);
            $this->error = $this->handOffPayment($payment, $this->purchase['id']) ?? '';
        } catch (KasabazaarApiException $e) {
            $this->error = $e->getMessage();
        }
    }

    public function payDeliveryFee(GuestCheckoutApi $guestApi, string $orderId): void
    {
        $this->error = '';

        try {
            $payment = $guestApi->payDeliveryFee($this->token, $orderId);
            session()->put(GuestCheckoutApi::PAYING_KEY, $this->token);
            $this->error = $this->handOffPayment($payment, $this->purchase['id']) ?? '';
        } catch (KasabazaarApiException $e) {
            $this->error = $e->getMessage();
        }
    }

    /**
     * @param  array<string, mixed>  $order
     */
    public function canReturn(array $order): bool
    {
        return $this->orderIsReturnable($order);
    }

    public function openReturnForm(string $orderId): void
    {
        $this->reset('returnReason', 'returnDetails');
        $this->resetErrorBag();
        $this->returnOrderId = $orderId;
    }

    public function requestReturn(GuestCheckoutApi $guestApi): void
    {
        $this->validate([
            'returnOrderId' => 'required|string',
            'returnReason' => 'required|string|max:500',
            'returnDetails' => 'nullable|string|max:2000',
        ], [], ['returnReason' => 'reason', 'returnDetails' => 'details']);

        try {
            $guestApi->requestReturn($this->token, $this->returnOrderId, $this->returnReason, $this->returnDetails ?: null);
            $this->purchase = $guestApi->show($this->token);
            $this->reset('returnOrderId', 'returnReason', 'returnDetails');
            $this->dispatch('toast', type: 'success', message: 'Return requested. We will tell you where to bring the item.');
        } catch (KasabazaarApiException $e) {
            $this->dispatch('toast', type: 'error', message: $e->getMessage());
        }
    }

    /**
     * Sends the guest to sign in or register, and back here to save the order.
     */
    public function signInToSave(bool $register = false): void
    {
        session()->put('url.intended', route('storefront.guest-order', $this->token));

        $this->redirect(route($register ? 'storefront.register' : 'storefront.login'), navigate: false);
    }

    public function saveToAccount(GuestCheckoutApi $guestApi): void
    {
        if (Auth::guest()) {
            $this->signInToSave();

            return;
        }

        try {
            $guestApi->claim($this->token);
        } catch (KasabazaarApiException $e) {
            $this->error = $e->getMessage();

            return;
        }

        session()->forget(GuestCheckoutApi::PAYING_KEY);
        session()->flash('order_saved', 'Saved. You can now follow this order from your account.');
        $this->redirect(route('storefront.account.orders'), navigate: false);
    }

    public function render()
    {
        return view('livewire.storefront.guest-order')->layout('storefront.layouts.app', [
            'title' => 'Your Order',
            'noindex' => true,
        ]);
    }
}
