<section class="fcms-gallery">
    @if (! empty($view->heading))
        <h2>{{ $view->heading }}</h2>
    @endif
    <div class="fcms-gallery__grid">
        @foreach (($view->items ?? []) as $item)
            <figure class="fcms-gallery__item">
                @if (! empty($item['url']))
                    <img src="{{ $item['url'] }}" alt="{{ $item['alt'] ?? '' }}" loading="lazy">
                @endif
                @if (! empty($item['caption']))
                    <figcaption>{{ $item['caption'] }}</figcaption>
                @endif
            </figure>
        @endforeach
    </div>
</section>
