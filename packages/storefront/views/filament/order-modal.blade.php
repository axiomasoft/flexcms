<div class="space-y-2 text-sm">
    <div><strong>{{ __('admin.commerce.columns.order_number') }}:</strong> {{ $record['id'] ?? '—' }}</div>
    <div><strong>{{ __('admin.commerce.columns.total') }}:</strong> {{ $record['total'] ?? '—' }}</div>
    <div><strong>{{ __('admin.commerce.shipping') }}:</strong> {{ $record['pickup'] ?? '—' }}</div>
    <div><strong>{{ __('admin.commerce.columns.status') }}:</strong> {{ $record['status'] ?? '—' }} / {{ $record['payment'] ?? '—' }} / {{ $record['fulfillment'] ?? '—' }}</div>
    <div><strong>{{ __('admin.commerce.columns.created_at') }}:</strong> {{ $record['date'] ?? '—' }}</div>
</div>
