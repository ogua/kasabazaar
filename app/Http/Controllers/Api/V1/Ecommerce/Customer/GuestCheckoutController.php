<?php

namespace App\Http\Controllers\Api\V1\Ecommerce\Customer;

use App\Enums\DeliveryMethod;
use App\Enums\EcommerceOrderPaymentStatus;
use App\Enums\EcommerceOrderStatus;
use App\Exceptions\InsufficientStockException;
use App\Http\Controllers\Api\V1\BaseApiController;
use App\Http\Resources\Ecommerce\EcommerceOrderGroupResource;
use App\Models\EcommerceCart;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderGroup;
use App\Services\DeliveryFeeService;
use App\Services\DeliveryOptionsService;
use App\Services\EcommercePaymentService;
use App\Services\GuestCheckoutService;
use App\Services\ReturnService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Checkout, payment and order follow-up for shoppers without an account.
 * See GuestCheckoutService for how a guest order is identified.
 */
class GuestCheckoutController extends BaseApiController
{
    public function __construct(
        protected GuestCheckoutService $guests,
        protected EcommercePaymentService $payments,
        protected DeliveryFeeService $deliveryFees,
    ) {}

    public function deliveryOptions(Request $request, DeliveryOptionsService $options): JsonResponse
    {
        $cart = EcommerceCart::where('session_id', $this->cartToken($request))
            ->whereNull('user_id')
            ->with('items.product.vendor')
            ->first();

        return $this->success($options->optionsFor($cart?->items ?? collect()));
    }

    public function checkout(Request $request): JsonResponse
    {
        $cartToken = $this->cartToken($request);

        $data = $request->validate([
            'email' => 'required|email|max:255',
            'full_name' => 'required|string|max:255',
            'phone' => ['required', 'string', 'max:30', 'regex:/^\+?[0-9\s\-()]{7,20}$/'],
            'country' => 'required|string|max:100',
            'region' => 'required|string|max:100',
            'city' => 'required|string|max:100',
            'street' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:500',
            'whatsapp_opt_in' => 'sometimes|boolean',
            'delivery_method' => ['sometimes', Rule::enum(DeliveryMethod::class)],
            'pickup_station_id' => ['required_if:delivery_method,pickup', 'nullable', 'uuid', Rule::exists('pickup_stations', 'id')->where('is_active', true)->where('is_pickup_point', true)],
        ], ['phone.regex' => 'Please enter a valid phone number.']);

        try {
            $group = $this->guests->checkout(
                $cartToken,
                $data,
                $data['notes'] ?? '',
                DeliveryMethod::from($data['delivery_method'] ?? DeliveryMethod::Delivery->value),
                $data['pickup_station_id'] ?? null,
                $request->boolean('whatsapp_opt_in'),
            );
        } catch (InsufficientStockException|\RuntimeException $e) {
            return $this->failed($e);
        }

        return $this->success($this->payload($group) + ['guest_access_token' => $group->guest_access_token], 'Order placed successfully.', 201);
    }

    public function show(Request $request): JsonResponse
    {
        return $this->success($this->payload($this->group($request)));
    }

    public function pay(Request $request): JsonResponse
    {
        $group = $this->group($request);

        abort_unless($group->payment_status === EcommerceOrderPaymentStatus::Pending, 422, 'This order has already been paid or can no longer be paid.');
        abort_unless((float) $group->total_ghs > 0, 422, 'Every order in this purchase was cancelled, so there is nothing to pay.');

        $gateway = $this->payments->getGateway($group->orders()->first()?->deliveryDetail?->country ?? 'Ghana');

        try {
            $result = $gateway === 'paystack'
                ? $this->payments->initiatePaystack($group, $group->user)
                : $this->payments->initiateStripe($group, $group->user);
        } catch (\RuntimeException $e) {
            return $this->failed($e);
        }

        return $this->success(['gateway' => $gateway] + $result);
    }

    public function payDeliveryFee(Request $request, string $id): JsonResponse
    {
        $order = $this->order($request, $id);

        try {
            return $this->success(['gateway' => 'paystack'] + $this->deliveryFees->initiate($order, $order->user));
        } catch (\RuntimeException $e) {
            return $this->failed($e);
        }
    }

    public function requestReturn(Request $request, string $id, ReturnService $returns): JsonResponse
    {
        $data = $request->validate([
            'reason' => 'required|string|max:500',
            'details' => 'nullable|string|max:2000',
        ]);

        $order = $this->order($request, $id);
        $return = $returns->request($order, $order->user, $data['reason'], $data['details'] ?? null);

        return $this->success(['id' => $return->id, 'return_number' => $return->return_number, 'status' => $return->status], 'Return requested.', 201);
    }

    /**
     * Confirm a payment on the guest's return from Paystack. Answers only for guest
     * purchases: anything else is a 404, so the storefront can ask that shopper to sign in.
     */
    public function verifyPaystack(Request $request): JsonResponse
    {
        $data = $request->validate(['reference' => 'required|string|max:100']);

        try {
            $metadata = $this->payments->paystackTransaction($data['reference'])['metadata'] ?? [];

            if (($metadata['type'] ?? null) === DeliveryFeeService::PAYMENT_TYPE) {
                $order = EcommerceOrder::with('orderGroup')->find($metadata['order_id'] ?? null);
                $group = $this->mustBeGuest($order?->orderGroup);
                $this->deliveryFees->verifyPaystack($data['reference']);

                return $this->confirmed($group, DeliveryFeeService::PAYMENT_TYPE);
            }

            $this->mustBeGuest(EcommerceOrderGroup::find($metadata['order_group_id'] ?? null));

            return $this->confirmed($this->payments->verifyAndRecordPaystack($data['reference']));
        } catch (\RuntimeException $e) {
            return $this->failed($e);
        }
    }

    public function verifyStripe(Request $request): JsonResponse
    {
        $data = $request->validate(['payment_intent_id' => 'required|string|max:255']);

        try {
            $intent = $this->payments->stripeIntent($data['payment_intent_id']);
            $this->mustBeGuest(EcommerceOrderGroup::find($intent->metadata['order_group_id'] ?? null));

            return $this->confirmed($this->payments->verifyAndRecordStripe($data['payment_intent_id']));
        } catch (\RuntimeException $e) {
            return $this->failed($e);
        }
    }

    public function claim(Request $request): JsonResponse
    {
        try {
            $group = $this->guests->claim($this->group($request), $request->user());
        } catch (\RuntimeException $e) {
            return $this->failed($e);
        }

        return $this->success($this->payload($group), 'Order saved to your account.');
    }

    private function cartToken(Request $request): string
    {
        $token = $request->header('X-Guest-Session-Id');

        abort_if(blank($token), 422, 'X-Guest-Session-Id header is required.');

        return $token;
    }

    private function group(Request $request): EcommerceOrderGroup
    {
        return $this->guests->find($request->header('X-Guest-Order-Token'));
    }

    /**
     * One order, only if it belongs to the purchase this token opens.
     */
    private function order(Request $request, string $id): EcommerceOrder
    {
        return $this->group($request)->orders()->with('user')->findOrFail($id);
    }

    private function mustBeGuest(?EcommerceOrderGroup $group): EcommerceOrderGroup
    {
        abort_unless($group?->isGuest() === true, 404, 'This payment does not belong to a guest order.');

        return $group;
    }

    private function confirmed(EcommerceOrderGroup $group, string $type = 'order'): JsonResponse
    {
        return $this->success([
            'type' => $type,
            'order_group_id' => $group->id,
            'order_group_number' => $group->order_group_number,
            'guest_access_token' => $group->guest_access_token,
            // False when the money arrived after the order was cancelled and is being refunded.
            'order_active' => $group->orders()->where('status', '!=', EcommerceOrderStatus::Cancelled->value)->exists(),
        ], 'Payment confirmed.');
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(EcommerceOrderGroup $group): array
    {
        $group->load(['user', 'orders.items.product.images', 'orders.deliveryDetail', 'orders.statusHistory', 'orders.shipment.trackingLogs', 'orders.vendor', 'orders.pickupStation', 'orders.warehouse', 'orders.returns.warehouse']);

        return (new EcommerceOrderGroupResource($group))->resolve(request()) + ['contact_email' => $group->user?->contactEmail()];
    }

    /**
     * Our own RuntimeExceptions carry a message meant for the shopper. Aborts and missing
     * models are RuntimeExceptions too, and must keep their own status.
     */
    private function failed(\Exception $e): JsonResponse
    {
        if (get_class($e) !== \RuntimeException::class && ! $e instanceof InsufficientStockException) {
            throw $e;
        }

        return $this->error($e->getMessage(), 422);
    }
}
