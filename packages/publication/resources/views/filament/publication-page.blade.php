<x-filament-panels::page>
    @php($summary = $this->currentSummary())
    @php($siteChanges = $this->pendingSiteChanges())
    @if ($siteChanges['hasChanges'])
        <x-filament::section icon="heroicon-o-exclamation-triangle" icon-color="warning">
            <x-slot name="heading">{{ __('admin.publication.site_changes.heading') }}</x-slot>
            <div class="space-y-1 text-sm text-gray-700 dark:text-gray-300">
                @if ($siteChanges['domain'] !== null)
                    <div>{{ __('admin.publication.site_changes.domain', $siteChanges['domain']) }}</div>
                @endif
                @if ($siteChanges['localesAdded'] !== [])
                    <div>{{ __('admin.publication.site_changes.locales_added', ['locales' => implode(', ', $siteChanges['localesAdded'])]) }}</div>
                @endif
                @if ($siteChanges['localesRemoved'] !== [])
                    <div>{{ __('admin.publication.site_changes.locales_removed', ['locales' => implode(', ', $siteChanges['localesRemoved'])]) }}</div>
                @endif
                @if ($siteChanges['error'] !== null)
                    <div>{{ __('admin.publication.site_changes.error', ['code' => $siteChanges['error']]) }}</div>
                @endif
            </div>
        </x-filament::section>
    @endif
    @php($scheduled = $this->scheduledReleases())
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

    @if ($scheduled !== [])
        <x-filament::section :heading="__('admin.publication.scheduled.heading')">
            <div class="divide-y divide-gray-200 dark:divide-white/10">
                @foreach ($scheduled as $item)
                    <div class="flex flex-wrap items-center justify-between gap-2 py-2 text-sm">
                        <div class="flex flex-wrap items-center gap-3">
                            <span class="font-medium">
                                {{ $item['withdraw'] ? __('admin.publication.scheduled.kind_unpublish') : __('admin.publication.scheduled.kind_publish') }}
                            </span>
                            <span class="text-gray-600 dark:text-gray-300">
                                {{ $item['documentId'] ?? __('admin.publication.scheduled.all_documents') }}
                            </span>
                            <span class="text-gray-500">
                                {{ $item['fireAt'] }} ({{ $this->siteTimezone() }})
                            </span>
                        </div>
                        <x-filament::button
                            size="xs"
                            color="danger"
                            wire:click="cancelScheduled(@js($item['requestKey']), @js($item['withdraw']))"
                        >
                            {{ __('admin.publication.actions.cancel_scheduled') }}
                        </x-filament::button>
                    </div>
                @endforeach
            </div>
        </x-filament::section>
    @endif

    {{ $this->table }}
</x-filament-panels::page>
