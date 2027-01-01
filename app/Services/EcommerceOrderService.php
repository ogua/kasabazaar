<?php

namespace App\Services;

use App\Enums\DeliveryMethod;
use App\Enums\EcommerceOrderPaymentStatus;
use App\Enums\EcommerceOrderStatus;
use App\Exceptions\InsufficientStockException;
use App\Models\Auction;
use App\Models\Coupon;
use App\Models\CouponUsage;
use App\Models\DeliveryAddress;
use App\Models\EcommerceCart;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderGroup;
use App\Models\EcommerceOrderItem;
use App\Models\EcommerceOrderStatusHistory;
use App\Models\EcommerceProduct;
use App\Models\ExchangeRateLog;
use App\Models\OrderDeliveryDetail;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\Ecommerce\EcommerceOrderPlaced;
use App\Notifications\Ecommerce\VendorNewOrderReceived;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class EcommerceOrderService
{
    public function __construct(
        protected EcommerceInventoryService $inventoryService,
        protected TaxService $taxService,
        protected ShippingService $shippingService,
        protected CouponService $couponService,
        protected PushNotificationService $pushService,
        protected DeliveryOptionsService $deliveryOptions,
        protected MembershipService $memberships,
        protected DeliveryFeeService $deliveryFees
    ) {}

    public function createFromCart(User $user, string $deliveryAddressId, string $notes = '', DeliveryMethod $localMethod = DeliveryMethod::Delivery, ?string $pickupStationId = null): EcommerceOrderGroup
    {
        $address = DeliveryAddress::where('user_id', $user->id)->findOrFail($deliveryAddressId);

        $cart = EcommerceCart::where('user_id', $user->id)->with('items.product.vendor')->firstOrFail();

        if ($cart->items->isEmpty()) {
            throw new \RuntimeException('Cart is empty.');
        }

        // Idempotent checkout guard (gap D.7): if the payment session dropped and
        // the shopper retries, reuse the still-pending group instead of creating
        // a duplicate order/stock deduction.
        $existingGroup = EcommerceOrderGroup::where('user_id', $user->id)
            ->where('payment_status', EcommerceOrderPaymentStatus::Pending->value)
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest()
            ->first();

        if ($existingGroup) {
            return $existingGroup->load(['orders.items', 'orders.deliveryDetail', 'orders.statusHistory', 'orders.vendor']);
        }

        return $this->retryOnNumberClash(fn () => $this->placeOrder($user, $cart, $address, $notes, $localMethod, $pickupStationId));
    }

    /**
     * Order numbers follow the day's highest, so two checkouts at the same moment can pick
     * the same one and the second insert fails. Run it again with a fresh number. Must wrap
     * the outermost transaction: inside one, the number would be read from the same snapshot.
     *
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    public function retryOnNumberClash(\Closure $callback): mixed
    {
        return retry(5, $callback, 50, fn (\Throwable $e) => $e instanceof UniqueConstraintViolationException
            && str_contains($e->getMessage(), 'number'));
    }

    /**
     * Turn a cart into an order group: one order per vendor and delivery method, stock taken,
     * cart emptied. Shared by signed-in checkout and guest checkout.
     *
     * @param  array<string, mixed>  $groupAttributes  Extra columns for the order group (guest access).
     */
    public function placeOrder(User $user, EcommerceCart $cart, DeliveryAddress $address, string $notes, DeliveryMethod $localMethod, ?string $pickupStationId, array $groupAttributes = []): EcommerceOrderGroup
    {
        foreach ($cart->items as $item) {
            $product = EcommerceProduct::find($item->ecommerce_product_id);

            if (! $product || $product->trashed()) {
                throw new \RuntimeException("Product '{$item->product?->name}' is no longer available.");
            }

            if (! $product->vendor_id) {
                throw new \RuntimeException("Product '{$product->name}' is not assigned to a vendor and cannot be ordered.");
            }

            if ($product->stock < $item->quantity) {
                throw new InsufficientStockException(
                    "Insufficient stock: {$product->name} has only {$product->stock} units available."
                );
            }
        }

        $rateLog = ExchangeRateLog::latest('created_at')->first();
        $rate = $rateLog?->rate ?? 1;

        return DB::transaction(function () use ($user, $cart, $address, $notes, $rate, $localMethod, $pickupStationId, $groupAttributes) {
            // One order per vendor and per delivery method: USA items travel with KASAROSE, the rest by the buyer's local choice.
            $itemsByVendor = $cart->items->groupBy(fn ($item) => $item->product->vendor_id.'|'.$this->deliveryOptions->methodFor($item, $localMethod)->value);
            $cartSubtotal = $cart->items->sum(fn ($item) => (float) $item->price_ghs * $item->quantity);

            [$coupon, $couponDiscountTotal] = $this->resolveCoupon($cart->coupon_code, $user, $cartSubtotal);

            // The membership discount comes off what is left after the coupon, and is spread over the vendor orders with it.
            $memberDiscountTotal = round(max(0, $cartSubtotal - $couponDiscountTotal) * $this->memberships->discountPercentFor($user) / 100, 2);
            $discountTotal = $couponDiscountTotal + $memberDiscountTotal;

            $group = EcommerceOrderGroup::create([
                'user_id' => $user->id,
                'subtotal_ghs' => 0,
                'total_ghs' => 0,
                'exchange_rate' => $rate,
                'payment_status' => EcommerceOrderPaymentStatus::Pending->value,
                'coupon_code' => $coupon?->code,
                'notes' => $notes,
                ...$groupAttributes,
            ]);

            $totals = ['subtotal' => 0, 'shipping' => 0, 'tax' => 0, 'discount' => 0, 'total' => 0];

            foreach ($itemsByVendor as $vendorItems) {
                $vendor = Vendor::findOrFail($vendorItems->first()->product->vendor_id);
                $method = $this->deliveryOptions->methodFor($vendorItems->first(), $localMethod);

                $order = $this->createVendorOrder(
                    $group,
                    $vendor,
                    $this->linesFromCartItems($vendorItems),
                    $address,
                    $notes,
                    $rate,
                    $cartSubtotal,
                    $discountTotal,
                    $coupon,
                    $method,
                    $vendorItems,
                    $method === DeliveryMethod::Pickup ? $pickupStationId : null
                );

                $totals['subtotal'] += $order->subtotal_ghs;
                $totals['shipping'] += $order->shipping_fee_ghs;
                $totals['tax'] += $order->tax_ghs;
                $totals['discount'] += $order->discount_ghs;
                $totals['total'] += $order->total_ghs;

                $this->inventoryService->deductForOrder($order->load('items'), $user);

                EcommerceOrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status' => EcommerceOrderStatus::AwaitingPayment->value,
                    'notes' => 'Order placed by customer, awaiting payment.',
                    'created_by' => $user->id,
                ]);

                $user->notify(new EcommerceOrderPlaced($order));

                // Anyone can place a guest order, so the vendor only hears about it once it
                // is paid for (EcommercePaymentService::markPaid()).
                if (! $user->is_guest) {
                    $vendor->user?->notify(new VendorNewOrderReceived($order));
                }
            }

            $group->update([
                'subtotal_ghs' => $totals['subtotal'],
                'shipping_fee_ghs' => $totals['shipping'],
                'tax_ghs' => $totals['tax'],
                'discount_ghs' => $totals['discount'],
                'membership_discount_ghs' => $memberDiscountTotal,
                'total_ghs' => $totals['total'],
                'total_usd' => $rate > 0 ? round($totals['total'] / $rate, 2) : null,
            ]);

            if ($coupon) {
                CouponUsage::create([
                    'coupon_id' => $coupon->id,
                    'user_id' => $user->id,
                    'order_group_id' => $group->id,
                    'discount_amount_ghs' => $couponDiscountTotal,
                ]);
                $coupon->increment('used_count');
            }

            $cart->items()->delete();
            $cart->update(['coupon_code' => null, 'discount_ghs' => 0]);

            $this->pushService->sendToUser(
                $user->id,
                'Order Placed',
                "Your order {$group->order_group_number} has been placed.",
                ['type' => 'ecommerce_order_group', 'order_group_id' => $group->id]
            );

            return $group->load(['orders.items', 'orders.deliveryDetail', 'orders.statusHistory', 'orders.vendor']);
        });
    }

    /**
     * Turn a won auction into a single-item order group at the winning price,
     * ready for the normal payment flow. The line has no ecommerce_product_id —
     * auction lots are not catalogue products — so inventory deduction skips it.
     */
    public function createFromAuction(Auction $auction, User $user, string $deliveryAddressId, string $notes = ''): EcommerceOrderGroup
    {
        $address = DeliveryAddress::where('user_id', $user->id)->findOrFail($deliveryAddressId);

        $rateLog = ExchangeRateLog::latest('created_at')->first();
        $rate = $rateLog?->rate ?? 1;

        return DB::transaction(function () use ($auction, $user, $address, $notes, $rate) {
            $vendor = Vendor::findOrFail($auction->vendor_id);
            $price = (float) $auction->current_price_ghs;

            $group = EcommerceOrderGroup::create([
                'user_id' => $user->id,
                'subtotal_ghs' => 0,
                'total_ghs' => 0,
                'exchange_rate' => $rate,
                'payment_status' => EcommerceOrderPaymentStatus::Pending->value,
                'notes' => $notes,
            ]);

            $order = $this->createVendorOrder(
                $group,
                $vendor,
                [[
                    'product_id' => null,
                    'name' => 'Auction: '.$auction->title,
                    'sku' => 'AUC-'.strtoupper(substr($auction->id, 0, 8)),
                    'quantity' => 1,
                    'unit_price' => $price,
                ]],
                $address,
                $notes,
                $rate,
                $price,
                0.0,
                null
            );

            EcommerceOrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => EcommerceOrderStatus::AwaitingPayment->value,
                'notes' => "Won at auction ({$auction->title}), awaiting payment.",
                'created_by' => $user->id,
            ]);

            $group->update([
                'subtotal_ghs' => $order->subtotal_ghs,
                'shipping_fee_ghs' => $order->shipping_fee_ghs,
                'tax_ghs' => $order->tax_ghs,
                'discount_ghs' => 0,
                'total_ghs' => $order->total_ghs,
                'total_usd' => $order->total_usd,
            ]);

            $user->notify(new EcommerceOrderPlaced($order));
            $vendor->user?->notify(new VendorNewOrderReceived($order));

            return $group->load(['orders.items', 'orders.deliveryDetail', 'orders.statusHistory', 'orders.vendor']);
        });
    }

    /**
     * Lock each cart item's product and price it at the current catalogue
     * price (discount first), so a price edited after add-to-cart is honoured.
     *
     * @return array<int, array{product_id: ?string, name: string, sku: ?string, quantity: int, unit_price: float}>
     */
    private function linesFromCartItems(\Illuminate\Support\Collection $cartItems): array
    {
        return $cartItems->map(function ($cartItem) {
            $product = EcommerceProduct::lockForUpdate()->findOrFail($cartItem->ecommerce_product_id);

            return [
                'product_id' => $product->id,
                'name' => $product->name,
                'sku' => $product->sku,
                'quantity' => (int) $cartItem->quantity,
                'unit_price' => (float) ($product->discount_price_ghs ?? $product->price_ghs),
            ];
        })->values()->all();
    }

    /**
     * @return array{0: ?Coupon, 1: float} the coupon (if still valid) and the total discount across the whole cart.
     */
    private function resolveCoupon(?string $code, User $user, float $cartSubtotal): array
    {
        if (! $code) {
            return [null, 0.0];
        }

        try {
            $result = $this->couponService->validate($code, $user, $cartSubtotal);

            return [$result['coupon'], $result['discount_ghs']];
        } catch (\RuntimeException) {
            // Coupon became invalid between cart-apply and checkout (expired, limit
            // reached) — drop it silently rather than blocking checkout entirely.
            return [null, 0.0];
        }
    }

    /**
     * @param  array<int, array{product_id: ?string, name: string, sku: ?string, quantity: int, unit_price: float}>  $lines
     */
    private function createVendorOrder(
        EcommerceOrderGroup $group,
        Vendor $vendor,
        array $lines,
        DeliveryAddress $address,
        string $notes,
        float $rate,
        float $cartSubtotal,
        float $couponDiscountTotal,
        ?Coupon $coupon,
        DeliveryMethod $method = DeliveryMethod::Delivery,
        ?\Illuminate\Support\Collection $cartItems = null,
        ?string $pickupStationId = null
    ): EcommerceOrder {
        $order = EcommerceOrder::create([
            'order_group_id' => $group->id,
            'user_id' => $group->user_id,
            'vendor_id' => $vendor->id,
            'branch_id' => $vendor->branch_id,
            'status' => EcommerceOrderStatus::AwaitingPayment->value,
            'payment_status' => EcommerceOrderPaymentStatus::Pending->value,
            'subtotal_ghs' => 0,
            'total_ghs' => 0,
            'exchange_rate' => $rate,
            'notes' => $notes,
            'coupon_code' => $coupon?->code,
        ]);

        $vendorSubtotal = 0;

        foreach ($lines as $line) {
            $lineTotal = round($line['unit_price'] * $line['quantity'], 2);
            $vendorSubtotal += $lineTotal;

            EcommerceOrderItem::create([
                'order_id' => $order->id,
                'ecommerce_product_id' => $line['product_id'],
                'product_name' => $line['name'],
                'product_sku' => $line['sku'],
                'quantity' => $line['quantity'],
                'unit_price_ghs' => $line['unit_price'],
                'total_ghs' => $lineTotal,
            ]);
        }

        $shipping = $cartItems
            ? $this->deliveryOptions->feeFor($method, $vendor, $address, $cartItems, $vendorSubtotal)
            : ['fee_ghs' => $this->shippingService->feeFor($vendor, $address, $vendorSubtotal), 'weight_kg' => null];
        // Delivery and KASAROSE shipping are quoted by the shipping team after they see the items and
        // paid separately by the customer, so nothing is added to this order's total here.
        $needsQuote = $this->deliveryFees->requiresQuote($method);
        $vendorShipping = $needsQuote ? 0.0 : $shipping['fee_ghs'];
        $vendorTax = $this->taxService->calculate($vendorSubtotal);
        $vendorDiscount = $cartSubtotal > 0 && $couponDiscountTotal > 0
            ? round($couponDiscountTotal * ($vendorSubtotal / $cartSubtotal), 2)
            : 0;

        $vendorTotal = round($vendorSubtotal + $vendorShipping + $vendorTax - $vendorDiscount, 2);

        $order->update([
            'subtotal_ghs' => $vendorSubtotal,
            'shipping_fee_ghs' => $vendorShipping,
            'delivery_method' => $method->value,
            'pickup_station_id' => $pickupStationId,
            'shipping_weight_kg' => $method === DeliveryMethod::KasaroseShipping ? ($shipping['weight_kg'] ?? null) : null,
            'delivery_fee_status' => $needsQuote ? DeliveryFeeService::AWAITING_QUOTE : DeliveryFeeService::NOT_REQUIRED,
            'tax_ghs' => $vendorTax,
            'discount_ghs' => $vendorDiscount,
            'total_ghs' => $vendorTotal,
            'total_usd' => $rate > 0 ? round($vendorTotal / $rate, 2) : null,
        ]);

        OrderDeliveryDetail::create([
            'order_id' => $order->id,
            'full_name' => $address->full_name,
            'phone' => $address->phone,
            'alternative_phone' => $address->alternative_phone,
            'email' => $address->email,
            'country' => $address->country,
            'region' => $address->region,
            'city' => $address->city,
            'suburb' => $address->suburb,
            'street' => $address->street,
            'house_number' => $address->house_number,
            'digital_address' => $address->digital_address,
            'landmark' => $address->landmark,
            'postal_code' => $address->postal_code,
            'latitude' => $address->latitude,
            'longitude' => $address->longitude,
            'delivery_notes' => $address->delivery_notes,
        ]);

        return $order;
    }
}
