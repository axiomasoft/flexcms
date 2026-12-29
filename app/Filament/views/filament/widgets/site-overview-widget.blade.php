<x-filament-widgets::widget>
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-xs font-medium text-gray-500">Site</p>
            <p class="mt-1 text-lg font-semibold">{{ $siteLabel }}</p>
            <p class="text-xs text-gray-400">Locale: {{ $localeLabel }}</p>
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-xs font-medium text-gray-500">Release</p>
            <p class="mt-1 text-lg font-semibold">{{ $releaseLabel }}</p>
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-xs font-medium text-gray-500">Pages</p>
            <p class="mt-1 text-lg font-semibold">{{ $pagesCount }}</p>
        </div>
        <div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            <p class="text-xs font-medium text-gray-500">Modules</p>
            <p class="mt-1 text-lg font-semibold">{{ $modulesCount }}</p>
        </div>
    </div>
</x-filament-widgets::widget>
