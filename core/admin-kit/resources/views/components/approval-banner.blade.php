<div class="rounded-lg border border-gray-200 px-4 py-3 text-sm dark:border-gray-700" data-approval-status="{{ $status }}">
    <span class="font-medium">{{ ucfirst($status) }}</span>
    @if ($message !== '')
        <span class="ml-2 text-gray-600 dark:text-gray-300">{{ $message }}</span>
    @endif
</div>
