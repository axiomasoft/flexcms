<section class="fcms-gallery">
    @if (! empty($view->heading))
        <h2>{{ $view->heading }}</h2>
    @endif
    <div class="fcms-gallery__grid">
        @foreach (($view->items ?? []) as $item)
            <figure class="fcms-gallery__item">
                @if (! empty($item['url']) || ! empty($item['src']))
                    <img src="{{ $item['url'] ?? $item['src'] }}" alt="{{ $item['alt'] ?? '' }}"
                         @if (! empty($item['width'])) width="{{ $item['width'] }}"@endif
                         @if (! empty($item['height'])) height="{{ $item['height'] }}"@endif
                         @if (! empty($item['srcset'])) srcset="{{ $item['srcset'] }}" sizes="{{ $item['sizes'] ?? '(min-width: 1024px) 33vw, (min-width: 640px) 50vw, 100vw' }}"@endif
                         @if (isset($item['focalX'], $item['focalY']) && is_numeric($item['focalX']) && is_numeric($item['focalY'])) style="object-position: {{ (float) $item['focalX'] }}% {{ (float) $item['focalY'] }}%;"@endif
                         loading="lazy" decoding="async">
                @endif
                @if (! empty($item['caption']))
                    <figcaption>{{ $item['caption'] }}</figcaption>
                @endif
            </figure>
        @endforeach
    </div>
</section>
