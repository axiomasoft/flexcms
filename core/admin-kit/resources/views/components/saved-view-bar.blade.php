<div class="flex flex-wrap items-center gap-2" data-saved-view-bar>
    @foreach ($presets as $preset)
        <span
            class="rounded-full px-3 py-1 text-xs font-medium {{ $activeId === $preset['id'] ? 'bg-primary-600 text-white' : 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200' }}"
            data-preset-id="{{ $preset['id'] }}"
        >{{ $preset['label'] }}</span>
    @endforeach
</div>
