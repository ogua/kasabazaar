<?php

namespace App\Services\Kasabazaar;

/**
 * Checkout without an account. The cart is identified by the same opaque token
 * as the guest cart; once placed, the purchase is reached with its own secret
 * token, which travels in a header so it stays out of the backend's URLs.
 */
class GuestCheckoutApi
{
    /**
     * Session key for the guest purchase being paid for in this browser, so the
     * payment callback knows where the shopper came from.
     */
    public const PAYING_KEY = 'guest_order_paying';

    public function __construct(protected KasabazaarClient $client) {}

    /**
     * @return array{total_items: int, methods: array<int, array<string, mixed>>}
     */
    public function deliveryOptions(): array
    {
        return $this->client->get('marketplace/guest/delivery-options', [], $this->cartHeader())->data;
    }

    /**
     * @param  array<string, mixed>  $data  Contact, address and delivery choice.
     * @return array<string, mixed> The order group, with its `guest_access_token`.
     */
    public function checkout(array $data): array
    {
        return $this->client->post('marketplace/guest/checkout', $data, $this->cartHeader())->data;
    }

    /**
     * @return array<string, mixed>
     */
    public function show(string $token): array
    {
        return $this->client->get('marketplace/guest/order', [], $this->orderHeader($token))->data;
    }

    /**
     * @return array<string, mixed>
     */
    public function initiatePayment(string $token): array
    {
        return $this->client->post('marketplace/guest/order/pay', [], $this->orderHeader($token))->data;
    }

    /**
     * @return array{gateway: string, authorization_url: string, reference: string}
     */
    public function payDeliveryFee(string $token, string $orderId): array
    {
        return $this->client->post("marketplace/guest/order/{$orderId}/delivery-fee/pay", [], $this->orderHeader($token))->data;
    }

    public function requestReturn(string $token, string $orderId, string $reason, ?string $details = null): array
    {
        return $this->client->post("marketplace/guest/order/{$orderId}/returns", ['reason' => $reason, 'details' => $details], $this->orderHeader($token))->data;
    }

    /**
     * Moves the purchase into the signed-in shopper's account.
     *
     * @return array<string, mixed>
     */
    public function claim(string $token): array
    {
        return $this->client->post('marketplace/guest/order/claim', [], $this->orderHeader($token))->data;
    }

    /**
     * @return array{type: string, order_group_id: string, guest_access_token: string, order_active: bool}
     */
    public function verifyPaystack(string $reference): array
    {
        return $this->client->post('marketplace/guest/payments/verify/paystack', ['reference' => $reference])->data;
    }

    /**
     * @return array{type: string, order_group_id: string, guest_access_token: string, order_active: bool}
     */
    public function verifyStripe(string $paymentIntentId): array
    {
        return $this->client->post('marketplace/guest/payments/verify/stripe', ['payment_intent_id' => $paymentIntentId])->data;
    }

    /**
     * @return array<string, string>
     */
    private function cartHeader(): array
    {
        return ['X-Guest-Session-Id' => CartApi::guestToken()];
    }

    /**
     * @return array<string, string>
     */
    private function orderHeader(string $token): array
    {
        return ['X-Guest-Order-Token' => $token];
    }
}
