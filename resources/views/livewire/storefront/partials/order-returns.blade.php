{{-- Returns on one order: existing ones, and the request form when $canReturn. The form
     binds returnReason and returnDetails and submits requestReturn() on the component. --}}
@if (! empty($order['returns']) || $canReturn)
    <section class="rounded-lg border border-border bg-surface px-4 py-4 mb-6" aria-labelledby="returns-{{ $order['id'] }}">
        <h2 id="returns-{{ $order['id'] }}" class="font-display font-semibold text-sm text-navy-900 uppercase tracking-wide mb-3">Returns</h2>

        @foreach ($order['returns'] ?? [] as $return)
            <div class="text-sm mb-3 pb-3 border-b border-border last:border-b-0 last:pb-0 last:mb-0">
                <p class="font-semibold text-fg">{{ $return['return_number'] }} · {{ Str::headline($return['status']) }}</p>
                <p class="text-muted">{{ $return['reason'] }}</p>
                @if ($return['status'] === 'approved' && ! empty($return['warehouse']))
                    <p class="mt-1 text-fg">Bring or send the item to <strong>{{ $return['warehouse']['name'] }}</strong>, {{ $return['warehouse']['address'] }}@if (! empty($return['warehouse']['phone'])) (tel. {{ $return['warehouse']['phone'] }})@endif.
                        We check it before it goes back to the vendor.</p>
                @elseif ($return['status'] === 'requested')
                    <p class="mt-1 text-muted">We are reviewing your request.</p>
                @elseif (! empty($return['staff_notes']) && $return['status'] === 'rejected')
                    <p class="mt-1 text-muted">{{ $return['staff_notes'] }}</p>
                @endif
            </div>
        @endforeach

        @if ($canReturn)
            @if ($formOpen)
                <form wire:submit="requestReturn" class="space-y-3">
                    <div>
                        <label for="return-reason" class="block text-sm font-medium text-fg mb-1">Why are you returning it?</label>
                        <input id="return-reason" type="text" wire:model="returnReason" maxlength="500" class="w-full border border-border rounded-sm px-3 py-2 text-sm focus:outline-none focus-visible:outline-2 focus-visible:outline-accent">
                        @error('returnReason')<p class="text-error text-xs mt-1">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <label for="return-details" class="block text-sm font-medium text-fg mb-1">More details (optional)</label>
                        <textarea id="return-details" wire:model="returnDetails" rows="3" maxlength="2000" class="w-full border border-border rounded-sm px-3 py-2 text-sm focus:outline-none focus-visible:outline-2 focus-visible:outline-accent"></textarea>
                    </div>
                    <p class="text-xs text-muted">Returns are accepted for {{ config('group.returns.window_days') }} days after delivery. The item comes to our warehouse and is checked before it goes back to the vendor.</p>
                    <div class="flex gap-2">
                        <x-storefront.ui.button type="submit" variant="primary" size="sm" wire:loading.attr="disabled" wire:target="requestReturn">Submit return request</x-storefront.ui.button>
                        <x-storefront.ui.button type="button" variant="secondary" size="sm" wire:click="{{ $closeAction }}">Cancel</x-storefront.ui.button>
                    </div>
                </form>
            @else
                <x-storefront.ui.button type="button" variant="secondary" size="sm" wire:click="{{ $openAction }}">Request a return</x-storefront.ui.button>
            @endif
        @endif
    </section>
@endif
