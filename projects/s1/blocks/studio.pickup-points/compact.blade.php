<ul class="pickup pickup__list pickup--compact" aria-label="{{ $view->label }}">
    @forelse ($view->items as $point)
        <li class="pickup__row"@if (isset($point->previewRef)) data-flex-ref="{{ $point->previewRef }}" data-flex-item-key="{{ $point->id }}"@endif>
            <span>{{ $point->address }}</span>
            <strong>{{ $point->title }}</strong>
            @if (isset($point->district))
                <span>{{ $point->district }}</span>
            @endif
            @if (isset($point->message))
                <span class="pickup__message">{{ $point->message }}</span>
            @endif
        </li>
    @empty
        <li>{{ $view->emptyText }}</li>
    @endforelse
</ul>
