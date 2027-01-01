{{-- Delivery cost of one order. $payAction is the Livewire action that pays it. --}}
@php
    $feeStatus = $order['delivery_fee_status'] ?? 'not_required';
    $deliveryLabel = match ($order['delivery_method'] ?? 'delivery') {
        'kasarose_shipping' => 'KASAROSE shipping (USA to Ghana)',
        'pickup' => 'Pickup',
        default => 'Delivery',
    };
@endphp
@if ($feeStatus !== 'not_required')
    <section class="rounded-lg border border-border bg-surface px-4 py-4 mb-6" aria-labelledby="delivery-cost-{{ $order['id'] }}">
        <h2 id="delivery-cost-{{ $order['id'] }}" class="font-display font-semibold text-sm text-navy-900 uppercase tracking-wide mb-2">{{ $deliveryLabel }}</h2>

        @if ($feeStatus === 'awaiting_quote')
            <p class="text-sm text-muted">
                Our shipping team is reviewing your items to set the delivery cost. We will notify you by SMS and email as soon as it is ready.
                Delivery is paid by you, separately from your items.
            </p>
        @elseif ($feeStatus === 'quoted')
            <div class="flex flex-col sm:flex-row sm:items-center gap-4">
                <div class="flex-1 text-sm">
                    <p class="font-semibold text-fg">Delivery cost: GHS {{ number_format($order['delivery_fee_ghs'], 2) }}</p>
                    @if (! empty($order['delivery_fee_notes']))
                        <p class="text-muted mt-0.5">{{ $order['delivery_fee_notes'] }}</p>
                    @endif
                    <p class="text-muted mt-0.5">Once you pay, our delivery team will contact you to plan the delivery.</p>
                </div>
                <x-storefront.ui.button variant="accent" wire:click="{{ $payAction }}" wire:loading.attr="disabled" wire:target="{{ $payAction }}" class="shrink-0">
                    <span wire:loading.remove wire:target="{{ $payAction }}" class="inline-flex items-center gap-2"><x-storefront.icon name="lock" class="w-4 h-4" /> Pay delivery cost</span>
                    <span wire:loading wire:target="{{ $payAction }}" class="inline-flex items-center gap-2"><x-storefront.ui.spinner class="w-4 h-4" /> Opening payment...</span>
                </x-storefront.ui.button>
            </div>
        @elseif ($feeStatus === 'paid')
            <p class="text-sm text-fg">
                <span class="inline-flex items-center gap-1.5 font-medium text-success"><x-storefront.icon name="check-circle" class="w-4 h-4" /> Delivery cost paid (GHS {{ number_format($order['delivery_fee_ghs'], 2) }})</span>
            </p>
            @if (! empty($order['delivery_scheduled_at']))
                <p class="text-sm mt-1">Delivery planned for <strong>{{ \Illuminate\Support\Carbon::parse($order['delivery_scheduled_at'])->timezone(config('app.timezone'))->format('D j M Y, g:i a') }}</strong>.</p>
                @if (! empty($order['delivery_plan_notes']))
                    <p class="text-sm text-muted mt-0.5">{{ $order['delivery_plan_notes'] }}</p>
                @endif
            @else
                <p class="text-sm text-muted mt-1">Our delivery team will contact you shortly to agree how and when your delivery will be made.</p>
            @endif
        @endif
    </section>
@endif
