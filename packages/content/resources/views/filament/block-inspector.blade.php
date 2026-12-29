<aside class="rounded-xl border border-gray-200 p-4 dark:border-gray-800" data-block-inspector="true" data-node-id="{{ $nodeId }}">
    <h2 class="text-sm font-semibold">Block Inspector ({{ $locale }})</h2>
    <div class="mt-3 space-y-2">
        @forelse ($fields as $fieldId)
            @php
                $ladder = $this->layerLadder($fieldId);
            @endphp
            <div class="rounded border border-gray-200 p-2 text-xs dark:border-gray-700" data-inspector-field="{{ $fieldId }}">
                <div class="flex items-center justify-between gap-2">
                    <span class="font-medium">{{ $fieldId }}</span>
                    <span class="rounded bg-gray-100 px-1.5 py-0.5 dark:bg-gray-800">{{ $ladder['source'] }}</span>
                </div>
                <div class="mt-1 flex flex-wrap gap-2 text-gray-500">
                    <span>Code: {{ is_scalar($ladder['layers']['code']) ? $ladder['layers']['code'] : '—' }}</span>
                    <span>Section: {{ is_scalar($ladder['layers']['section']) ? $ladder['layers']['section'] : '—' }}</span>
                    <span>Local: {{ $ladder['hasLocalOverride'] && is_scalar($ladder['layers']['local']) ? $ladder['layers']['local'] : '—' }}</span>
                </div>
                @if ($ladder['hasLocalOverride'])
                    <button type="button" wire:click="resetOverride({{ \Illuminate\Support\Js::from($fieldId) }})" class="mt-2 text-primary-600 underline">
                        Reset override
                    </button>
                @endif
            </div>
        @empty
            <p class="text-xs text-gray-500">Select a block to inspect inherited layers.</p>
        @endforelse
    </div>
</aside>
