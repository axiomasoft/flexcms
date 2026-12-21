@foreach ($view->items as $offer)
    <article class="compact" data-variant-id="{{ $offer->variantId }}" data-available="{{ $offer->available ? 'true' : 'false' }}">
        <data value="{{ $offer->price['minor'] }}" data-currency="{{ $offer->price['currency'] }}">{{ number_format($offer->price['minor'] / 100, 2, ',', ' ') }} ₽</data>
        <h3>{{ $offer->title }}</h3>
        @if ($offer->available)
            <a href="/shop?ids={{ $offer->variantId }}">К товару</a>
        @endif
    </article>
@endforeach
