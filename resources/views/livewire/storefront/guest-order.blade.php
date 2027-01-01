<div class="max-w-4xl mx-auto px-4 sm:px-6 py-8">
    @if ($notFound)
        <x-storefront.ui.empty-state icon="box" title="We could not open this order" description="Check that you copied the whole link from our email or text message. If you saved this order to an account, sign in to see it in My Orders.">
            <x-slot:action>
                <div class="flex flex-wrap justify-center gap-3">
                    <x-storefront.ui.button href="{{ route('storefront.account.orders') }}" variant="primary">Go to My Orders</x-storefront.ui.button>
                    <x-storefront.ui.button href="{{ route('storefront.contact') }}" variant="secondary">Contact support</x-storefront.ui.button>
                </div>
            </x-slot:action>
        </x-storefront.ui.empty-state>
    @elseif ($unavailable)
        <x-storefront.ui.empty-state icon="exclamation-circle" title="We cannot load your order right now" description="Nothing has changed on your order. Please try this link again in a few minutes." />
    @else
        @php
            $orders = $purchase['orders'] ?? [];
            $expired = ($purchase['payment_status'] ?? null) === 'failed';
        @endphp

        <h1 class="font-display font-bold text-2xl text-navy-900">Your order</h1>
        <p class="text-sm text-muted mt-1 mb-6">
            @if (count($orders) > 1) Your items are in {{ count($orders) }} separate orders. @endif
            @if (! empty($purchase['contact_email'])) Updates go to {{ $purchase['contact_email'] }}. @endif
            Keep this link private: anyone who has it can see this page.
        </p>

        @if (session('delivery_fee_paid'))
            <x-storefront.ui.alert variant="success" class="mb-6">{{ session('delivery_fee_paid') }}</x-storefront.ui.alert>
        @endif

        @if ($error)
            <x-storefront.ui.alert variant="error" class="mb-6">{{ $error }}</x-storefront.ui.alert>
        @endif

        @if ($this->awaitingPayment())
            <div class="flex flex-col sm:flex-row sm:items-center gap-4 rounded-lg border border-warning/30 bg-warning/5 px-4 py-4 mb-6">
                <div class="flex-1 text-sm">
                    <p class="font-semibold text-fg">Payment not completed: GHS {{ number_format((float) $purchase['total_ghs'], 2) }}</p>
                    <p class="text-muted">
                        Please pay by {{ \Illuminate\Support\Carbon::parse($purchase['created_at'])->addHours(config('group.guest_checkout.payment_hours'))->timezone(config('app.timezone'))->format('D j M, g:i a') }}.
                        After that the order is cancelled and the items go back on sale.
                    </p>
                </div>
                <x-storefront.ui.button variant="accent" wire:click="payNow" wire:loading.attr="disabled" wire:target="payNow" class="shrink-0">
                    <span wire:loading.remove wire:target="payNow" class="inline-flex items-center gap-2"><x-storefront.icon name="lock" class="w-4 h-4" /> Complete payment</span>
                    <span wire:loading wire:target="payNow" class="inline-flex items-center gap-2"><x-storefront.ui.spinner class="w-4 h-4" /> Opening payment...</span>
                </x-storefront.ui.button>
            </div>
        @elseif ($expired)
            <x-storefront.ui.alert variant="warning" class="mb-6">
                <p class="font-semibold">This order was cancelled because it was not paid in time.</p>
                <p class="mt-1">You have not been charged for it. If you still want the items, <a href="{{ route('storefront.shop') }}" class="underline">add them to your cart again</a>. If you did pay, <a href="{{ route('storefront.contact') }}" class="underline">contact us</a>.</p>
            </x-storefront.ui.alert>
        @endif

        @if ($this->isPaid())
            <section class="flex flex-col sm:flex-row sm:items-center gap-4 rounded-lg border border-border bg-surface px-4 py-4 mb-6" aria-labelledby="save-order-heading">
                <div class="flex-1 text-sm">
                    <h2 id="save-order-heading" class="font-semibold text-fg">Save this order to an account (optional)</h2>
                    <p class="text-muted">Your link keeps working if you don't. Once saved, the order moves to My Orders and this link stops working.</p>
                </div>
                @auth
                    <x-storefront.ui.button variant="secondary" wire:click="saveToAccount" wire:loading.attr="disabled" wire:target="saveToAccount" class="shrink-0">Save to my account</x-storefront.ui.button>
                @else
                    <div class="flex gap-2 shrink-0">
                        <x-storefront.ui.button variant="secondary" wire:click="signInToSave(true)">Create account</x-storefront.ui.button>
                        <x-storefront.ui.button variant="tertiary" wire:click="signInToSave">Sign in</x-storefront.ui.button>
                    </div>
                @endauth
            </section>
        @endif

        @foreach ($orders as $order)
            <article wire:key="guest-order-{{ $order['id'] }}" @class(['pt-8 mt-8 border-t border-border' => ! $loop->first]) aria-label="Order {{ $order['order_number'] }}">
                <div class="flex flex-wrap items-center gap-3 mb-6">
                    <h2 class="font-display font-semibold text-lg text-navy-900">{{ $order['order_number'] }}</h2>
                    <x-storefront.ui.badge :variant="$order['status'] === 'awaiting_payment' ? 'warning' : 'default'">{{ Str::headline($order['status']) }}</x-storefront.ui.badge>
                    <span class="text-sm text-muted">Sold by {{ $order['vendor']['business_name'] ?? '—' }}</span>
                </div>

                @if ($order['status'] !== 'cancelled')
                    @include('livewire.storefront.partials.order-delivery-cost', ['order' => $order, 'payAction' => "payDeliveryFee('{$order['id']}')"])
                    @include('livewire.storefront.partials.order-pickup', ['order' => $order])
                @endif
                @include('livewire.storefront.partials.order-status-timeline', ['order' => $order])
                @include('livewire.storefront.partials.order-items', ['order' => $order])
                @include('livewire.storefront.partials.order-returns', [
                    'order' => $order,
                    'canReturn' => $this->canReturn($order),
                    'formOpen' => $returnOrderId === $order['id'],
                    'openAction' => "openReturnForm('{$order['id']}')",
                    'closeAction' => "\$set('returnOrderId', null)",
                ])
                @include('livewire.storefront.partials.order-totals', ['order' => $order])
            </article>
        @endforeach
    @endif
</div>
