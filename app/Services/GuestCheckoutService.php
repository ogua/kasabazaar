<?php

namespace App\Services;

use App\Enums\DeliveryMethod;
use App\Enums\EcommerceOrderPaymentStatus;
use App\Enums\EcommerceOrderStatus;
use App\Enums\UserStatus;
use App\Models\DeliveryAddress;
use App\Models\EcommerceCart;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderGroup;
use App\Models\EcommerceOrderStatusHistory;
use App\Models\EcommerceReturn;
use App\Models\User;
use App\Notifications\Ecommerce\EcommerceOrderCancelled;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Checkout without an account.
 *
 * Every guest purchase gets its own login-less user row, so the rest of the marketplace
 * (notifications, staff screens, payouts) treats it like any other order. It is never
 * matched to an existing account by email: typing someone's address must not reveal or
 * touch their account. The guest returns to the order with the group's random token.
 */
class GuestCheckoutService
{
    public const EXPIRED_REASON = 'Payment was not completed in time.';

    private const LOADS = ['orders.items', 'orders.deliveryDetail', 'orders.statusHistory', 'orders.vendor'];

    public function __construct(
        protected EcommerceOrderService $orders,
        protected EcommerceInventoryService $inventory,
    ) {}

    /**
     * @param  array{email: string, full_name: string, phone: string, country: string, region: string, city: string, street?: ?string}  $contact
     */
    public function checkout(string $cartToken, array $contact, string $notes, DeliveryMethod $method, ?string $pickupStationId, bool $whatsappOptIn): EcommerceOrderGroup
    {
        $cartKey = hash('sha256', $cartToken);

        return $this->orders->retryOnNumberClash(fn () => DB::transaction(function () use ($cartToken, $cartKey, $contact, $notes, $method, $pickupStationId, $whatsappOptIn) {
            // Locked, so a double click waits here and then finds the cart already empty.
            $cart = EcommerceCart::where('session_id', $cartToken)->whereNull('user_id')->lockForUpdate()->first();

            if (! $cart || $cart->items()->doesntExist()) {
                return $this->justPlaced($cartKey) ?? throw new \RuntimeException('Your cart is empty.');
            }

            $guest = $this->createGuest($contact, $whatsappOptIn);

            $address = DeliveryAddress::create([
                'user_id' => $guest->id,
                'full_name' => $contact['full_name'],
                'phone' => $contact['phone'],
                'email' => $contact['email'],
                'country' => $contact['country'],
                'region' => $contact['region'],
                'city' => $contact['city'],
                'street' => $contact['street'] ?? null,
                'is_default' => true,
            ]);

            return $this->orders->placeOrder($guest, $cart->load('items.product.vendor'), $address, $notes, $method, $pickupStationId, [
                'guest_access_token' => Str::random(40),
                'guest_cart_key' => $cartKey,
            ]);
        }));
    }

    /**
     * The purchase behind a guest's private link.
     */
    public function find(?string $token): EcommerceOrderGroup
    {
        abort_if(blank($token), 404, 'We could not find that order.');

        $group = EcommerceOrderGroup::where('guest_access_token', $token)->first();

        abort_unless($group !== null, 404, 'We could not find that order.');

        return $group;
    }

    /**
     * Move a paid guest purchase into the signed-in customer's account and retire its link.
     *
     * Unpaid purchases are refused: signed-in checkout reuses a recent unpaid order, so one
     * claimed here would be handed back in place of the customer's next cart.
     */
    public function claim(EcommerceOrderGroup $group, User $user): EcommerceOrderGroup
    {
        return DB::transaction(function () use ($group, $user) {
            $group = EcommerceOrderGroup::lockForUpdate()->findOrFail($group->id);

            if (! $group->isGuest()) {
                throw new \RuntimeException('This order has already been saved to an account.');
            }

            if ($group->payment_status !== EcommerceOrderPaymentStatus::Paid) {
                throw new \RuntimeException('Pay for this order first, then save it to your account.');
            }

            $guest = $group->user;
            $orderIds = $group->orders()->pluck('id');

            $group->auditAs('claimed', "Guest purchase {$group->order_group_number} saved to the account of {$user->name}")->update([
                'user_id' => $user->id,
                'guest_access_token' => null,
                'guest_cart_key' => null,
            ]);

            EcommerceOrder::whereIn('id', $orderIds)->update(['user_id' => $user->id]);
            EcommerceReturn::whereIn('order_id', $orderIds)->update(['user_id' => $user->id]);
            DeliveryAddress::where('user_id', $guest->id)->update(['user_id' => $user->id, 'is_default' => false]);

            // The row stays (stock logs point at it) but no longer holds anyone's details.
            $guest->disableLogging()->forceFill(['name' => 'Guest', 'phone' => null, 'guest_email' => null])->save();

            return $group->fresh(self::LOADS);
        });
    }

    /**
     * Cancel guest purchases nobody paid for and put their stock back on sale.
     */
    public function expireUnpaid(): int
    {
        $cutoff = now()->subHours((int) config('ecommerce.guest_order_payment_hours'));
        $expired = 0;

        EcommerceOrderGroup::whereNotNull('guest_access_token')
            ->where('payment_status', EcommerceOrderPaymentStatus::Pending->value)
            ->where('created_at', '<', $cutoff)
            ->pluck('id')
            ->each(function (string $id) use (&$expired) {
                try {
                    $expired += $this->expire($id) ? 1 : 0;
                } catch (\Throwable $e) {
                    // One bad purchase must not keep the rest holding stock.
                    report($e);
                }
            });

        return $expired;
    }

    private function expire(string $groupId): bool
    {
        return DB::transaction(function () use ($groupId): bool {
            // Same lock as EcommercePaymentService::markPaid(): a payment landing now wins or waits.
            $group = EcommerceOrderGroup::lockForUpdate()->find($groupId);

            if ($group?->payment_status !== EcommerceOrderPaymentStatus::Pending) {
                return false;
            }

            $group->auditAs('expired', "Guest purchase {$group->order_group_number} cancelled: not paid in time")
                ->update(['payment_status' => EcommerceOrderPaymentStatus::Failed->value]);

            $unpaid = $group->orders()
                ->whereIn('status', [EcommerceOrderStatus::Pending->value, EcommerceOrderStatus::AwaitingPayment->value])
                ->with(['items', 'user'])
                ->get();

            foreach ($unpaid as $order) {
                $this->inventory->restoreForOrder($order, $order->user);

                $order->update([
                    'status' => EcommerceOrderStatus::Cancelled->value,
                    'payment_status' => EcommerceOrderPaymentStatus::Failed->value,
                    'cancelled_reason' => self::EXPIRED_REASON,
                ]);

                EcommerceOrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status' => EcommerceOrderStatus::Cancelled->value,
                    'notes' => self::EXPIRED_REASON,
                ]);

                $order->user->notify(new EcommerceOrderCancelled($order));
            }

            return true;
        });
    }

    /**
     * The storefront retries a checkout whose reply it never received. The first attempt
     * emptied the cart, so hand back the order it created.
     */
    private function justPlaced(string $cartKey): ?EcommerceOrderGroup
    {
        return EcommerceOrderGroup::where('guest_cart_key', $cartKey)
            ->where('payment_status', EcommerceOrderPaymentStatus::Pending->value)
            ->where('created_at', '>=', now()->subMinutes(30))
            ->latest()
            ->first()
            ?->load(self::LOADS);
    }

    /**
     * @param  array{email: string, full_name: string, phone: string}  $contact
     */
    private function createGuest(array $contact, bool $whatsappOptIn): User
    {
        $guest = (new User)->disableLogging()->forceFill([
            'name' => $contact['full_name'],
            'email' => 'guest-'.Str::uuid().'@guest.invalid',
            'guest_email' => $contact['email'],
            'phone' => $contact['phone'],
            'password' => Hash::make(Str::random(64)),
            'role' => 'customer',
            'status' => UserStatus::Inactive,
            'is_guest' => true,
        ]);

        $guest->save();

        if ($whatsappOptIn) {
            $guest->setWhatsappConsent(true);
        }

        return $guest;
    }
}
