@php
    use App\Filament\Pages\ContainerLoad;
    use App\Filament\Resources\ProductResource;
    use App\Filament\Resources\ShipmentResource;

    $limits = ['space' => 'Space', 'weight' => 'Weight', 'floor' => 'Floor area'];
    $statuses = [
        'empty' => ['Nothing to measure yet', 'gray'],
        'space' => ['Space left', 'success'],
        'nearly_full' => ['Nearly full', 'warning'],
        'full' => ['Full', 'danger'],
        'unknown' => ['Can\'t confirm', 'gray'],
    ];
    $percent = fn (float $value): string => rtrim(rtrim(number_format($value, 1), '0'), '.').'%';
@endphp

<x-filament-panels::page>
    {{ $this->form }}

    @if ($load === null)
        <x-filament::section>
            <p class="text-sm text-gray-500 dark:text-gray-400">
                {{ filled($container) ? 'This branch has no shipments in that container.' : 'Choose a container to see how full it is.' }}
            </p>
        </x-filament::section>
    @else
        @php
            $fill = $load['fill'];
            [$statusLabel, $statusColor] = $statuses[$load['status']];
            $own = $load['shipments']->filter(fn (array $row): bool => $row['shipment']->branch_id === $branchId);
            $others = $load['shipments']->reject(fn (array $row): bool => $row['shipment']->branch_id === $branchId);
        @endphp

        <x-filament::section>
            <div class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <p class="text-sm text-gray-500 dark:text-gray-400">CON{{ $number }} · {{ $fill['name'] }}</p>
                    <p class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">About {{ $percent($fill['fill']) }} full</p>
                </div>
                <x-filament::badge :color="$statusColor" size="lg">
                    {{ $statusLabel }}{{ $load['marked_full'] ? ' (marked by staff)' : '' }}
                </x-filament::badge>
            </div>

            <div class="mt-4 grid gap-4 md:grid-cols-3">
                @foreach ($limits as $key => $label)
                    @php($value = $fill['percents'][$key])
                    <div>
                        <div class="flex justify-between text-sm">
                            <span class="text-gray-500 dark:text-gray-400">{{ $label }}{{ $key === $fill['limited_by'] && $fill['fill'] > 0 ? ' (fills first)' : '' }}</span>
                            <span class="font-medium text-gray-950 dark:text-white">{{ $percent($value) }}</span>
                        </div>
                        <div class="mt-1 h-2 overflow-hidden rounded-full bg-gray-200 dark:bg-gray-700" role="progressbar" aria-label="{{ $label }}" aria-valuemin="0" aria-valuemax="100" aria-valuenow="{{ min($value, 100) }}">
                            <div class="h-2 rounded-full" style="width: {{ min($value, 100) }}%; background-color: rgb(var(--{{ $value >= 100 ? 'danger' : ($value >= config('containers.nearly_full_percent') ? 'warning' : 'success') }}-500))"></div>
                        </div>
                    </div>
                @endforeach
            </div>

            <p class="mt-4 text-sm text-gray-500 dark:text-gray-400">
                An estimate from usual item sizes, allowing for gaps between cargo. Careful loading, such as goods stacked on furniture or inside vehicles, can fit more.
            </p>

            @if ($fill['does_not_fit'] !== [])
                <p class="mt-2 text-sm text-danger-600 dark:text-danger-400">Too big for this container's door: {{ implode(', ', $fill['does_not_fit']) }}.</p>
            @endif

            @if ($fill['room_for'] !== [] && in_array($load['status'], ['space', 'nearly_full', 'empty'], true))
                <p class="mt-4 text-sm font-medium text-gray-950 dark:text-white">Room left for about one of these:</p>
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach ($fill['room_for'] as $room)
                        <x-filament::badge color="gray">{{ number_format($room['count']) }} × {{ $room['name'] }}</x-filament::badge>
                    @endforeach
                </div>
            @endif
        </x-filament::section>

        @if ($load['trial'])
            @php($trial = $load['trial'])
            <x-filament::section>
                <x-slot name="heading">
                    {{ ['yes' => 'It should fit', 'no' => 'It is not likely to fit', 'unknown' => 'Can\'t confirm that it fits'][$trial['verdict']] }}
                </x-slot>
                <p class="text-sm text-gray-500 dark:text-gray-400">
                    With {{ ContainerLoad::shipmentLabel($trial['shipment']) }} ({{ number_format($trial['pieces']) }} pieces) the container would be about {{ $percent($trial['fill']) }} full.
                    @if ($load['marked_full']) Staff have marked this container full. @endif
                    @if ($trial['pieces'] === 0) This shipment has no items yet. @endif
                    @if ($trial['unsized'] > 0) {{ number_format($trial['unsized']) }} of its pieces have no size, so it would take more room than shown. @endif
                    @if ($trial['does_not_fit'] !== []) Too big for the door: {{ implode(', ', $trial['does_not_fit']) }}. @endif
                </p>
            </x-filament::section>
        @endif

        @if ($load['unsized'] !== [])
            <x-filament::section collapsible>
                <x-slot name="heading">{{ number_format($load['unsized_pieces']) }} of {{ number_format($load['pieces']) }} pieces have no size</x-slot>
                <x-slot name="description">They are not in the figures above, so the container is fuller than shown.</x-slot>
                <ul class="divide-y divide-gray-200 dark:divide-white/10">
                    @foreach ($load['unsized'] as $item)
                        <li class="flex items-center justify-between gap-4 py-2 text-sm text-gray-950 dark:text-white">
                            <span>{{ number_format($item['qty']) }} × {{ $item['name'] }}</span>
                            @if ($item['product_id'] && auth()->user()->can('update_product'))
                                <x-filament::link :href="ProductResource::getUrl('edit', ['record' => $item['product_id']])" target="_blank">Set size</x-filament::link>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </x-filament::section>
        @endif

        <x-filament::section>
            <x-slot name="heading">Shipments in this container ({{ $load['shipments']->count() }})</x-slot>
            <div class="overflow-x-auto">
                <table class="w-full text-left text-sm text-gray-950 dark:text-white">
                    <thead>
                        <tr class="text-gray-500 dark:text-gray-400">
                            <th class="py-2 font-medium">Shipment</th>
                            <th class="py-2 font-medium">Pieces</th>
                            <th class="py-2 font-medium">Without a size</th>
                            <th class="py-2 font-medium">Share of container</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-200 dark:divide-white/10">
                        @foreach ($own->sortByDesc('share') as $row)
                            <tr wire:key="load-{{ $row['shipment']->id }}">
                                <td class="py-2">
                                    <x-filament::link :href="ShipmentResource::getUrl('edit', ['record' => $row['shipment']])">{{ ContainerLoad::shipmentLabel($row['shipment']) }}</x-filament::link>
                                </td>
                                <td class="py-2">{{ number_format($row['pieces']) }}</td>
                                <td class="py-2">{{ $row['unsized'] > 0 ? number_format($row['unsized']) : '–' }}</td>
                                <td class="py-2">{{ $percent($row['share']) }}</td>
                            </tr>
                        @endforeach
                        @if ($others->isNotEmpty())
                            <tr>
                                <td class="py-2">Other branches ({{ $others->count() }} {{ Str::plural('shipment', $others->count()) }})</td>
                                <td class="py-2">{{ number_format($others->sum('pieces')) }}</td>
                                <td class="py-2">{{ $others->sum('unsized') > 0 ? number_format($others->sum('unsized')) : '–' }}</td>
                                <td class="py-2">{{ $percent($others->sum('share')) }}</td>
                            </tr>
                        @endif
                    </tbody>
                </table>
            </div>
        </x-filament::section>
    @endif
</x-filament-panels::page>
