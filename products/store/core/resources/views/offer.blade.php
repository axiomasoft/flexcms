<article data-variant-id="{{ $item->variantId }}" data-available="{{ $item->available ? 'true' : 'false' }}">
    <h3>{{ $item->title }}</h3>
    <data value="{{ $item->price['minor'] }}" data-currency="{{ $item->price['currency'] }}">{{ number_format($item->price['minor']/100, 2, ',', ' ') }} ₽</data>
    @if ($item->available)
        <form method="post" action="/carts">
            @csrf
            <input type="hidden" name="variantId" value="{{ $item->variantId }}">
            <input type="hidden" name="clientKey" value="{{ Illuminate\Support\Str::uuid() }}">
            <button type="submit">В корзину</button>
        </form>
    @else
        <p>Недоступно для заказа</p>
    @endif
</article>
