<x-filament-panels::page>
    <div class="space-y-4">
        <div class="flex flex-wrap gap-2 items-center">
            <input
                type="search"
                wire:model.live.debounce.200ms="searchQuery"
                placeholder="Search settings or .env keys..."
                class="w-full max-w-md rounded-lg border border-gray-300 px-3 py-2 text-sm dark:border-gray-700 dark:bg-gray-900"
            />
        </div>

        <div class="grid gap-3">
            @forelse ($this->filteredSettings() as $setting)
                <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-800" data-setting-key="{{ $setting->key }}">
                    <div class="flex items-center justify-between gap-2">
                        <div>
                            <h3 class="text-sm font-semibold">{{ $setting->label }}</h3>
                            <p class="text-xs text-gray-500">{{ $setting->key }} · {{ $setting->category->label() }}</p>
                        </div>
                        @if ($setting->envLocked)
                            <span class="rounded bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-900/40 dark:text-amber-200" data-env-locked="true">
                                Read-only (.env{{ $setting->envKey ? ': '.$setting->envKey : '' }})
                            </span>
                        @elseif ($setting->readOnly)
                            <span class="rounded bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-700 dark:bg-gray-800 dark:text-gray-300">
                                Read-only
                            </span>
                        @endif
                    </div>
                    @if ($setting->description !== '')
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">{{ $setting->description }}</p>
                    @endif
                </div>
            @empty
                <p class="text-sm text-gray-500">No settings match the current filter.</p>
            @endforelse
        </div>
    </div>
</x-filament-panels::page>
