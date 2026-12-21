@foreach ($view->items as $offer)
    <article data-variant-id="{{ $offer->variantId }}" data-available="{{ $offer->available ? 'true' : 'false' }}">
        <h3>{{ $offer->title }}</h3>
        <data value="{{ $offer->price['minor'] }}" data-currency="{{ $offer->price['currency'] }}">{{ number_format($offer->price['minor'] / 100, 2, ',', ' ') }} ₽</data>
        @if ($offer->available)
            <a href="/shop?ids={{ $offer->variantId }}">Выбрать количество</a>
        @endif
    </article>
@endforeach
