<div class="space-y-2 text-sm">
    @forelse ($uses as $use)
        <div class="rounded border p-3">
            <div class="font-medium">{{ $use['placement']['id'] ?? '—' }} (v{{ $use['placement']['version'] ?? 1 }})</div>
            <div class="text-xs text-gray-500">
                {{ ($use['revoked'] ?? false) ? __('admin.media.statuses.revoked') : __('admin.media.statuses.granted') }}
                · {{ count($use['locations'] ?? []) }}
            </div>
        </div>
    @empty
        <div class="text-gray-500">{{ __('admin.common.labels.none') }}</div>
    @endforelse
</div>
