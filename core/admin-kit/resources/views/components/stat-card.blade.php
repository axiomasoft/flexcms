<div class="rounded-xl border border-gray-200 bg-white p-4 dark:border-gray-700 dark:bg-gray-900" data-stat-card>
    <p class="text-xs font-medium text-gray-500 dark:text-gray-400">{{ $label }}</p>
    <p class="mt-1 text-2xl font-semibold">{{ $value }}</p>
    @if ($description !== null && $description !== '')
        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">{{ $description }}</p>
    @endif
</div>
