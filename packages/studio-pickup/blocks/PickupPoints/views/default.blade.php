<section class="pickup" aria-label="{{ $view->label }}">
    <ul class="pickup__list">
        @forelse ($view->items as $point)
            <li class="pickup__row">
                <h3>{{ $point->title }}</h3>
                <p>{{ $point->address }}</p>
                @if (isset($point->district))
                    <p>{{ $point->district }}</p>
                @endif
                @if (isset($point->message))
                    <p class="pickup__message">{{ $point->message }}</p>
                @endif
            </li>
        @empty
            <li>{{ $view->emptyText }}</li>
        @endforelse
    </ul>
</section>
