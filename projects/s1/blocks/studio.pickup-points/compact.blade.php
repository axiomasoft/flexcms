<ul class="pickup pickup__list pickup--compact" aria-label="{{ $view->label }}">
    @forelse ($view->items as $point)
        <li class="pickup__row">
            <span>{{ $point->address }}</span>
            <strong>{{ $point->title }}</strong>
            @if (isset($point->district))
                <span>{{ $point->district }}</span>
            @endif
        </li>
    @empty
        <li>{{ $view->emptyText }}</li>
    @endforelse
</ul>
