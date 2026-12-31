<div class="flex flex-col items-center justify-center rounded-xl border border-dashed border-gray-300 p-8 text-center dark:border-gray-700" data-empty-state>
    <p class="text-base font-medium">{{ $heading }}</p>
    @if ($description !== '')
        <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">{{ $description }}</p>
    @endif
</div>
