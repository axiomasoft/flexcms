<section class="pickup pickup--agency">
    <h2>{{ $view->label }}</h2>
    <ol class="pickup__list">
        @forelse ($view->items as $point)
            <li class="pickup__row">
                <strong>{{ $point->title }}</strong>
                <span>{{ $point->address }}</span>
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
    </ol>
</section>
