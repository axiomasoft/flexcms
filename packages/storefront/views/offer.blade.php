<article data-variant-id="{{ $item->variantId }}" data-available="{{ $item->available ? 'true' : 'false' }}">
    <h3>{{ $item->title }}</h3>
    <data value="{{ $item->price['minor'] }}" data-currency="{{ $item->price['currency'] }}">{{ number_format($item->price['minor']/100, 2, ',', ' ') }} ₽</data>
    @if ($item->available)
        <form id="cart-v1" method="post" action="/carts">
            @csrf
            <input type="hidden" name="clientKey" value="{{ Illuminate\Support\Str::uuid() }}">
            <button type="submit" form="cart-v1">В корзину</button>
        </form>
    @else
        <p>Недоступно для заказа</p>
    @endif
</article>
