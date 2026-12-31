<dl class="divide-y divide-gray-200 text-sm dark:divide-gray-700" data-diff-viewer>
    @foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key)
        <div class="grid grid-cols-3 gap-2 py-1.5">
            <dt class="font-medium">{{ $key }}</dt>
            <dd class="text-gray-500">{{ is_scalar($before[$key] ?? null) ? (string) $before[$key] : '—' }}</dd>
            <dd class="font-medium">{{ is_scalar($after[$key] ?? null) ? (string) $after[$key] : '—' }}</dd>
        </div>
    @endforeach
</dl>
