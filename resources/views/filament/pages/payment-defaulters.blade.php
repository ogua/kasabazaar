<x-filament-panels::page>
    @php($summary = $this->summary())

    <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach ([
            'Overdue shipments' => number_format($summary['count']),
            'Total overdue' => '$'.number_format($summary['owed'], 2),
            'Of which over 90 days' => '$'.number_format($summary['over_90'], 2),
            'Late fees included' => '$'.number_format($summary['fees'], 2),
        ] as $label => $value)
            <x-filament::section compact>
                <p class="text-sm text-gray-500 dark:text-gray-400">{{ $label }}</p>
                <p class="mt-1 text-xl font-semibold text-gray-950 dark:text-white">{{ $value }}</p>
            </x-filament::section>
        @endforeach
    </div>

    {{ $this->table }}
</x-filament-panels::page>
