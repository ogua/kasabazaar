<?php

namespace App\Services;

use App\Enums\EcommerceOrderPaymentStatus;
use App\Enums\EcommerceOrderStatus;
use App\Enums\VendorTransactionType;
use App\Models\EcommerceOrder;
use App\Models\EcommerceOrderGroup;
use App\Models\EcommerceOrderStatusHistory;
use App\Models\EcommerceProduct;
use App\Models\User;
use App\Models\VendorTransaction;
use App\Notifications\Ecommerce\EcommerceOrderPaymentConfirmed;
use App\Notifications\Ecommerce\OrderUpdate;
use App\Notifications\Ecommerce\VendorNewOrderReceived;
use App\Services\Audit\Audit;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Stripe\PaymentIntent;
use Stripe\StripeClient;

class EcommercePaymentService
{
    public function __construct(
        protected PushNotificationService $pushService,
        protected EcommerceInventoryService $inventory,
    ) {}

    public function getGateway(string $country): string
    {
        return stripos($country, 'ghana') !== false ? 'paystack' : 'stripe';
    }

    public function initiatePaystack(EcommerceOrderGroup $group, User $user, string $client = 'web'): array
    {
        $amountPesewas = (int) round($group->total_ghs * 100);

        $response = Http::withToken(config('services.paystack.secret_key'))
            ->post(config('services.paystack.payment_url').'/transaction/initialize', [
                'email' => $user->contactEmail(),
                'amount' => $amountPesewas,
                'currency' => 'GHS',
                'callback_url' => $this->resolveCallbackUrl($client),
                'metadata' => [
                    'type' => 'ecommerce_order_group',
                    'order_group_id' => $group->id,
                    'user_id' => $user->id,
                ],
            ]);

        if (! $response->successful() || ! $response->json('status')) {
            throw new \RuntimeException($response->json('message') ?? 'Failed to initiate Paystack payment.');
        }

        return [
            'gateway' => 'paystack',
            'authorization_url' => $response->json('data.authorization_url'),
            'reference' => $response->json('data.reference'),
            'access_code' => $response->json('data.access_code'),
        ];
    }

    public function initiateStripe(EcommerceOrderGroup $group, User $user): array
    {
        $stripe = new StripeClient(config('services.stripe.secret_key'));

        $amountCents = (int) round($group->total_usd * 100);

        $intent = $stripe->paymentIntents->create([
            'amount' => $amountCents,
            'currency' => 'usd',
            'receipt_email' => $user->contactEmail(),
            'metadata' => [
                'type' => 'ecommerce_order_group',
                'order_group_id' => $group->id,
                'user_id' => $user->id,
            ],
        ]);

        return [
            'gateway' => 'stripe',
            'client_secret' => $intent->client_secret,
            'payment_intent_id' => $intent->id,
        ];
    }

    /**
     * A successful Paystack transaction, straight from Paystack.
     *
     * @return array<string, mixed>
     *
     * @throws \RuntimeException when it was not paid.
     */
    public function paystackTransaction(string $reference): array
    {
        $response = Http::withToken(config('services.paystack.secret_key'))
            ->get(config('services.paystack.payment_url').'/transaction/verify/'.rawurlencode($reference));

        if (! $response->successful() || $response->json('data.status') !== 'success') {
            throw new \RuntimeException('Paystack payment verification failed.');
        }

        return $response->json('data');
    }

    public function verifyAndRecordPaystack(string $reference): EcommerceOrderGroup
    {
        $transaction = $this->paystackTransaction($reference);
        $group = EcommerceOrderGroup::findOrFail($transaction['metadata']['order_group_id'] ?? null);

        $this->markPaid($group, 'paystack', $reference, (int) ($transaction['amount'] ?? 0), (string) ($transaction['currency'] ?? ''));

        return $group->fresh();
    }

    public function stripeIntent(string $paymentIntentId): PaymentIntent
    {
        return (new StripeClient(config('services.stripe.secret_key')))->paymentIntents->retrieve($paymentIntentId);
    }

    public function verifyAndRecordStripe(string $paymentIntentId): EcommerceOrderGroup
    {
        $intent = $this->stripeIntent($paymentIntentId);

        if ($intent->status !== 'succeeded') {
            throw new \RuntimeException('Stripe payment not yet succeeded.');
        }

        $groupId = $intent->metadata['order_group_id'] ?? null;
        $group = EcommerceOrderGroup::findOrFail($groupId);

        $this->markPaid($group, 'stripe', $paymentIntentId, (int) $intent->amount_received, (string) $intent->currency);

        return $group->fresh();
    }

    private function resolveCallbackUrl(string $client): string
    {
        $url = config("ecommerce.checkout_callback_urls.{$client}");

        if (! $url) {
            throw new \RuntimeException("No checkout callback URL configured for client '{$client}'.");
        }

        return $url;
    }

    /**
     * Record a confirmed payment. The browser callback and the gateway's webhook both end up
     * here, often at the same moment, so the group is locked and only the first one acts.
     *
     * The amount is checked against what is owed: the gateway's metadata only says which
     * purchase a payment claims to be for, not that it paid for it.
     */
    private function markPaid(EcommerceOrderGroup $group, string $gateway, string $reference, int $amountMinor, string $currency): void
    {
        $paidOrders = DB::transaction(function () use ($group, $gateway, $reference, $amountMinor, $currency): ?Collection {
            $group = EcommerceOrderGroup::lockForUpdate()->findOrFail($group->id);

            if ($group->payment_status === EcommerceOrderPaymentStatus::Paid) {
                return null; // already processed (idempotency)
            }

            $dueMinor = (int) round((float) ($gateway === 'stripe' ? $group->total_usd : $group->total_ghs) * 100);

            if (strtoupper($currency) !== ($gateway === 'stripe' ? 'USD' : 'GHS') || $amountMinor < $dueMinor) {
                throw new \RuntimeException('The amount paid does not match the order total.');
            }

            $orders = $group->orders()->with(['items', 'vendor.user', 'user'])->get();
            $payable = $orders->where('status', '!=', EcommerceOrderStatus::Cancelled)->values();
            $wasExpired = $group->payment_status === EcommerceOrderPaymentStatus::Failed;

            if ($payable->isEmpty() && $wasExpired && $group->isGuest()) {
                $payable = $this->reinstateExpired($orders);
            }

            $group->update([
                'payment_status' => EcommerceOrderPaymentStatus::Paid->value,
                'payment_gateway' => $gateway,
                'payment_reference' => $reference,
            ]);

            foreach ($payable as $order) {
                $order->update([
                    'payment_status' => EcommerceOrderPaymentStatus::Paid->value,
                    'payment_gateway' => $gateway,
                    'payment_reference' => $reference,
                    'status' => EcommerceOrderStatus::Paid->value,
                ]);

                EcommerceOrderStatusHistory::create([
                    'order_id' => $order->id,
                    'status' => EcommerceOrderStatus::Paid->value,
                    'notes' => "Payment confirmed via {$gateway}.",
                    'created_by' => $order->user_id,
                ]);

                $this->creditVendorWallet($order);

                $order->user->notify(new EcommerceOrderPaymentConfirmed($order));

                if ($group->isGuest()) {
                    $order->vendor?->user?->notify(new VendorNewOrderReceived($order));
                }
            }

            if ($payable->isEmpty()) {
                $this->recordPaymentOnCancelled($group, $orders, $gateway, $reference);
            } elseif ($amountMinor > $dueMinor) {
                Audit::event($group, 'overpaid', "Purchase {$group->order_group_number} was paid more than it owed: refund the difference", [
                    'paid' => $amountMinor / 100,
                    'due' => $dueMinor / 100,
                    'currency' => strtoupper($currency),
                ], true);
            }

            return $payable;
        });

        if ($paidOrders === null || $paidOrders->isEmpty()) {
            return;
        }

        $this->pushService->sendToUser(
            $group->user_id,
            'Payment Confirmed',
            "Payment for order {$group->order_group_number} received.",
            ['type' => 'ecommerce_order_group', 'order_group_id' => $group->id]
        );
    }

    /**
     * A guest finished paying after the unpaid order had expired and its stock was released.
     * Take the stock again if every item is still there; otherwise nothing is reinstated.
     * Orders staff cancelled themselves (cancelled_by) are left alone.
     *
     * @param  Collection<int, EcommerceOrder>  $orders
     * @return Collection<int, EcommerceOrder>
     */
    private function reinstateExpired(Collection $orders): Collection
    {
        $expired = $orders->whereNull('cancelled_by')->values();
        $needed = $expired->flatMap->items->groupBy('ecommerce_product_id')->map->sum('quantity');

        $products = EcommerceProduct::whereIn('id', $needed->keys())->where('is_active', true)->lockForUpdate()->get()->keyBy('id');

        if ($needed->contains(fn (int $quantity, string $id) => ($products->get($id)?->stock ?? 0) < $quantity)) {
            return collect();
        }

        foreach ($expired as $order) {
            $this->inventory->deductForOrder($order, $order->user);
            $order->update(['cancelled_reason' => null]);
        }

        return $expired;
    }

    /**
     * Money arrived for a purchase with nothing left standing. Keep the orders cancelled,
     * record the payment, and flag it so staff refund it.
     *
     * @param  Collection<int, EcommerceOrder>  $orders
     */
    private function recordPaymentOnCancelled(EcommerceOrderGroup $group, Collection $orders, string $gateway, string $reference): void
    {
        foreach ($orders as $order) {
            $order->update([
                'payment_status' => EcommerceOrderPaymentStatus::Paid->value,
                'payment_gateway' => $gateway,
                'payment_reference' => $reference,
            ]);

            EcommerceOrderStatusHistory::create([
                'order_id' => $order->id,
                'status' => EcommerceOrderStatus::Cancelled->value,
                'notes' => 'Payment arrived after this order was cancelled. Refund the customer.',
            ]);
        }

        Audit::event($group, 'paid_after_cancellation', "Purchase {$group->order_group_number} was paid after it was cancelled: refund the customer", [
            'gateway' => $gateway,
            'reference' => $reference,
        ], true);

        $first = $orders->first();
        $first?->user->notify(new OrderUpdate($first, 'Payment received for a cancelled order', 'Your payment arrived after this order had been cancelled. We will refund it to the payment method you used.'));
    }

    private function creditVendorWallet(EcommerceOrder $order): void
    {
        $vendor = $order->vendor;

        if (! $vendor) {
            return;
        }

        $wallet = $vendor->wallet()->firstOrCreate([]);

        $commission = round((float) $order->total_ghs * ((float) $vendor->commission_rate / 100), 2);
        $vendorAmount = round((float) $order->total_ghs - $commission, 2);

        $wallet->pending_balance_ghs = (float) $wallet->pending_balance_ghs + $vendorAmount;
        $wallet->lifetime_earnings_ghs = (float) $wallet->lifetime_earnings_ghs + $vendorAmount;
        $wallet->save();

        VendorTransaction::create([
            'vendor_id' => $vendor->id,
            'ecommerce_order_id' => $order->id,
            'type' => VendorTransactionType::SaleCredit->value,
            'amount_ghs' => $vendorAmount,
            'balance_after_ghs' => $wallet->pending_balance_ghs,
            'description' => "Sale credit for order {$order->order_number}.",
        ]);

        if ($commission > 0) {
            VendorTransaction::create([
                'vendor_id' => $vendor->id,
                'ecommerce_order_id' => $order->id,
                'type' => VendorTransactionType::CommissionFee->value,
                'amount_ghs' => -$commission,
                'balance_after_ghs' => $wallet->pending_balance_ghs,
                'description' => "Marketplace commission ({$vendor->commission_rate}%) for order {$order->order_number}.",
            ]);
        }
    }
}
