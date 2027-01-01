@if ($notFound)
    <div class="max-w-7xl mx-auto px-4 sm:px-6 py-20">
        <x-storefront.ui.empty-state icon="box" title="Order not found" description="This order may not exist or you don't have access to it.">
            <x-slot:action>
                <x-storefront.ui.button href="{{ route('storefront.account.orders') }}" variant="primary">Back to Orders</x-storefront.ui.button>
            </x-slot:action>
        </x-storefront.ui.empty-state>
    </div>
@else
    @php $cancellable = in_array($order['status'], ['pending', 'awaiting_payment']); @endphp

    <x-storefront.account-layout :title="'Order '.$order['order_number']">
        <div class="flex flex-wrap items-center justify-between gap-3 mb-6">
            <div class="flex items-center gap-3">
                <x-storefront.ui.badge :variant="$this->awaitingPayment() ? 'warning' : 'default'">{{ Str::headline($order['status']) }}</x-storefront.ui.badge>
                <span class="text-sm text-muted">Sold by {{ $order['vendor']['business_name'] ?? '—' }}</span>
            </div>
            @if ($cancellable)
                <button
                    type="button"
                    wire:click="cancel"
                    wire:confirm="Cancel this order?"
                    wire:loading.attr="disabled"
                    wire:target="cancel"
                    class="inline-flex items-center gap-2 text-sm font-medium text-error border border-error rounded-sm px-3 py-1.5 hover:bg-error hover:text-white disabled:opacity-60"
                >
                    <span wire:loading.remove wire:target="cancel">Cancel Order</span>
                    <span wire:loading wire:target="cancel" class="inline-flex items-center gap-2"><x-storefront.ui.spinner class="w-4 h-4" /> Cancelling...</span>
                </button>
            @endif
        </div>

        @if ($this->awaitingPayment())
            <div class="flex flex-col sm:flex-row sm:items-center gap-4 rounded-lg border border-warning/30 bg-warning/5 px-4 py-4 mb-6">
                <x-storefront.icon name="exclamation-circle" class="hidden sm:block w-6 h-6 text-warning shrink-0" />
                <div class="flex-1 text-sm">
                    <p class="font-semibold text-fg">Payment not completed</p>
                    <p class="text-muted">This order is reserved for you but won't be processed until it's paid. Payment covers every item you ordered in the same checkout.</p>
                </div>
                <x-storefront.ui.button variant="accent" wire:click="payNow" wire:loading.attr="disabled" wire:target="payNow" class="shrink-0">
                    <span wire:loading.remove wire:target="payNow" class="inline-flex items-center gap-2"><x-storefront.icon name="lock" class="w-4 h-4" /> Complete payment</span>
                    <span wire:loading wire:target="payNow" class="inline-flex items-center gap-2"><x-storefront.ui.spinner class="w-4 h-4" /> Opening payment...</span>
                </x-storefront.ui.button>
            </div>
        @endif

        @if (session('delivery_fee_paid'))
            <x-storefront.ui.alert variant="success" class="mb-6">{{ session('delivery_fee_paid') }}</x-storefront.ui.alert>
        @endif

        @include('livewire.storefront.partials.order-delivery-cost', ['order' => $order, 'payAction' => 'payDeliveryFee'])

        @include('livewire.storefront.partials.order-pickup', ['order' => $order])

        @include('livewire.storefront.partials.order-status-timeline', ['order' => $order])

        @include('livewire.storefront.partials.order-items', ['order' => $order])

        @include('livewire.storefront.partials.order-returns', [
            'order' => $order,
            'canReturn' => $this->canRequestReturn(),
            'formOpen' => $showReturnForm,
            'openAction' => "\$set('showReturnForm', true)",
            'closeAction' => "\$set('showReturnForm', false)",
        ])

        @include('livewire.storefront.partials.order-totals', ['order' => $order])

        @if ($order['status'] === 'delivered' && empty($order['rating']))
            <x-storefront.ui.card>
                @if ($rated)
                    <p class="text-success text-sm font-medium">Thanks for rating this order!</p>
                @else
                    <h2 class="font-display font-semibold text-sm text-navy-900 uppercase tracking-wide mb-3">Rate this order</h2>
                    <div class="flex items-center gap-3 mb-3">
                        <select wire:model="ratingValue" class="border border-border rounded-sm px-3 py-2 text-sm max-w-28 focus:outline-none focus-visible:outline-2 focus-visible:outline-accent">
                            <option value="5">5 stars</option>
                            <option value="4">4 stars</option>
                            <option value="3">3 stars</option>
                            <option value="2">2 stars</option>
                            <option value="1">1 star</option>
                        </select>
                    </div>
                    <textarea wire:model="ratingComment" rows="2" placeholder="Comments (optional)" class="w-full border border-border rounded-sm px-3 py-2 text-sm mb-3 focus:outline-none focus-visible:outline-2 focus-visible:outline-accent"></textarea>
                    <x-storefront.ui.button variant="primary" size="sm" wire:click="submitRating" wire:loading.attr="disabled" wire:target="submitRating">
                        <span wire:loading.remove wire:target="submitRating">Submit Rating</span>
                        <span wire:loading wire:target="submitRating" class="inline-flex items-center gap-2"><x-storefront.ui.spinner class="w-4 h-4" /> Submitting...</span>
                    </x-storefront.ui.button>
                @endif
            </x-storefront.ui.card>
        @endif
    </x-storefront.account-layout>
@endif
