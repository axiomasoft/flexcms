<div class="space-y-3 text-sm">
    <div>
        <div class="text-xs font-medium text-gray-500">{{ __('admin.forms.fields.receipt') }}</div>
        <div class="font-mono">{{ $record['receipt'] ?? '—' }}</div>
    </div>
    <div>
        <div class="text-xs font-medium text-gray-500">{{ __('admin.forms.fields.reply') }}</div>
        <div>{{ $record['reply'] ?? '—' }}</div>
    </div>
    <div>
        <div class="text-xs font-medium text-gray-500">{{ __('admin.forms.fields.body') }}</div>
        <div class="whitespace-pre-wrap">{{ $record['body'] ?? '' }}</div>
    </div>
</div>
