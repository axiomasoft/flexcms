<x-filament-panels::page>
    @php($summary = $this->currentSummary())
    <div class="grid grid-cols-1 gap-4 md:grid-cols-3">
        <x-filament::section>
            <div class="text-sm text-gray-500">{{ __('admin.publication.current') }}</div>
            <div class="mt-1 text-2xl font-semibold">
                {{ $summary['generation'] !== null ? 'g'.$summary['generation'] : '—' }}
            </div>
        </x-filament::section>
        <x-filament::section>
            <div class="text-sm text-gray-500">{{ __('admin.publication.columns.release_id') }}</div>
            <div class="mt-1 text-lg font-medium">{{ $summary['release'] ?? '—' }}</div>
        </x-filament::section>
        <x-filament::section>
            <div class="text-sm text-gray-500">{{ __('admin.publication.columns.pages_count') }}</div>
            <div class="mt-1 text-2xl font-semibold">{{ $summary['pagesCount'] }}</div>
        </x-filament::section>
    </div>

    {{ $this->table }}
</x-filament-panels::page>
