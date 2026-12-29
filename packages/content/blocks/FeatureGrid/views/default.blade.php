<section class="fcms-feature-grid">
    @if (! empty($view->heading))
        <h2 class="fcms-feature-grid__title">{{ $view->heading }}</h2>
    @endif
    <div class="fcms-feature-grid__items">
        @foreach (($view->items ?? []) as $item)
            <article class="fcms-feature-card">
                @if (! empty($item['title']))
                    <h3>{{ $item['title'] }}</h3>
                @endif
                @if (! empty($item['description']))
                    <p>{{ $item['description'] }}</p>
                @endif
            </article>
        @endforeach
    </div>
</section>
