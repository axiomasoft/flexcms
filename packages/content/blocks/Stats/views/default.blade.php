<dl class="fcms-stats">
    @foreach (($view->items ?? []) as $item)
        <div class="fcms-stats__item">
            <dt>{{ $item['label'] ?? '' }}</dt>
            <dd>{{ $item['value'] ?? '' }}</dd>
        </div>
    @endforeach
</dl>
