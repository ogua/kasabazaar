<div class="grid sm:grid-cols-2 gap-6 mb-6">
    <x-storefront.ui.card>
        <h2 class="font-display font-semibold text-sm text-navy-900 uppercase tracking-wide mb-3">Order Total</h2>
        <div class="space-y-1.5 text-sm">
            <div class="flex justify-between"><span class="text-muted">Subtotal</span><span class="tabular-nums">GHS {{ number_format($order['subtotal_ghs'] ?? 0, 2) }}</span></div>
            @if (($order['delivery_fee_status'] ?? 'not_required') === 'not_required')
                <div class="flex justify-between"><span class="text-muted">Shipping</span><span class="tabular-nums">GHS {{ number_format($order['shipping_fee_ghs'] ?? 0, 2) }}</span></div>
            @endif
            <div class="flex justify-between"><span class="text-muted">Tax</span><span class="tabular-nums">GHS {{ number_format($order['tax_ghs'] ?? 0, 2) }}</span></div>
            @if (($order['discount_ghs'] ?? 0) > 0)
                <div class="flex justify-between text-success"><span>Discount</span><span class="tabular-nums">-GHS {{ number_format($order['discount_ghs'], 2) }}</span></div>
            @endif
            <div class="flex justify-between font-semibold text-navy-900 pt-1.5 border-t border-border"><span>Total</span><span class="tabular-nums">GHS {{ number_format($order['total_ghs'] ?? 0, 2) }}</span></div>
        </div>
    </x-storefront.ui.card>

    @if (! empty($order['delivery_detail']))
        <x-storefront.ui.card>
            <h2 class="font-display font-semibold text-sm text-navy-900 uppercase tracking-wide mb-3">Delivery Address</h2>
            <p class="text-sm text-fg">{{ $order['delivery_detail']['full_name'] }} &middot; {{ $order['delivery_detail']['phone'] }}</p>
            <p class="text-sm text-muted mt-1">{{ collect([$order['delivery_detail']['street'] ?? null, $order['delivery_detail']['city'] ?? null, $order['delivery_detail']['region'] ?? null])->filter()->implode(', ') }}</p>
        </x-storefront.ui.card>
    @endif
</div>
