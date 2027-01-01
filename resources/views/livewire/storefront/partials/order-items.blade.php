<div class="border border-border rounded-lg overflow-hidden mb-6">
    <table class="w-full text-sm">
        <thead class="bg-surface-muted text-xs uppercase tracking-wide text-muted">
            <tr>
                <th class="text-left px-4 py-3 font-semibold">Product</th>
                <th class="text-center px-4 py-3 font-semibold">Qty</th>
                <th class="text-right px-4 py-3 font-semibold">Unit Price</th>
                <th class="text-right px-4 py-3 font-semibold">Total</th>
            </tr>
        </thead>
        <tbody class="divide-y divide-border">
            @foreach ($order['items'] ?? [] as $item)
                <tr>
                    <td class="px-4 py-3 font-medium text-fg">{{ $item['product_name'] }}</td>
                    <td class="px-4 py-3 text-center tabular-nums">{{ $item['quantity'] }}</td>
                    <td class="px-4 py-3 text-right tabular-nums">GHS {{ number_format($item['unit_price_ghs'], 2) }}</td>
                    <td class="px-4 py-3 text-right font-medium tabular-nums">GHS {{ number_format($item['total_ghs'], 2) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
