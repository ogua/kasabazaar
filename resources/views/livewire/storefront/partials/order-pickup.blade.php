@if (($order['delivery_method'] ?? null) === 'pickup' && ! empty($order['pickup_station']))
    <section class="rounded-lg border border-border bg-surface px-4 py-4 mb-6">
        <h2 class="font-display font-semibold text-sm text-navy-900 uppercase tracking-wide mb-2">Pickup station</h2>
        <p class="text-sm font-semibold text-fg">{{ $order['pickup_station']['name'] }}</p>
        <p class="text-sm text-muted">{{ $order['pickup_station']['address'] }}</p>
        @if (! empty($order['pickup_station']['opening_hours']))<p class="text-sm text-muted">{{ $order['pickup_station']['opening_hours'] }}</p>@endif
        @if (! empty($order['pickup_station']['phone']))<p class="text-sm text-muted">{{ $order['pickup_station']['phone'] }}</p>@endif
        <p class="text-xs text-muted mt-2">
            @if (($order['status'] ?? '') === 'ready_for_pickup')
                <span class="font-semibold text-success">Ready to collect.</span> Bring your order number ({{ $order['order_number'] }}).
            @else
                We will tell you when your order is ready to collect. It is checked at our warehouse first.
            @endif
        </p>
    </section>
@endif
