<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Магазин · Самовывоз</title>
    <style>
        body{font:1.1rem/1.55 system-ui;color:#192f2d;background:#f4f4ee;margin:0}
        main{max-width:36rem;margin:6vh auto;padding:1.5rem}
        article,section{background:white;border-radius:1rem;padding:1.5rem;margin-block:1rem}
        a{color:#155751}small{color:#855120}h1,h3{margin:.3rem 0}data{font-size:1.45rem}
        button,input{padding:.7rem 1rem;border-radius:.6rem;font:inherit}
        button{background:#175852;color:white;border:0;margin-top:1rem;cursor:pointer}
        input{border:1px solid #9aaa9e;width:5rem}code{overflow-wrap:anywhere}
    </style>
</head>
<body><main>
<a href="/shop">Магазин</a> · <small>Тестовая покупка</small>
@if (isset($offers))
    <h1>Самовывоз</h1>
    @forelse ($offers as $item)
        @include('storefront::offer')
    @empty
        <p>Нет доступных товаров</p>
    @endforelse
@elseif(isset($order))
    <h1>Заказ принят. Оплата не проводилась</h1>
    <code>{{ $order['orderId'] }}</code>
    @include('storefront::summary', ['terms' => $order['terms']])
    <p>{{ implode(' · ', $order['current']) }}</p>
@else
    @if ($action === 'quotes')
        <h1>Подтверждение заказа</h1>
        @include('storefront::summary', ['terms' => $result['terms']])
        <p>Предложение действует до {{ $result['expiresAt'] }}</p>
        <form method="post" action="/orders">
            @foreach (['cartId', 'cartVersion', 'offerId', 'termsHash'] as $field)
                <input type="hidden" name="{{ $field }}" value="{{ $result[$field] }}">
            @endforeach
            <input type="hidden" name="expectedTotal[minor]" value="{{ $result['total']['minor'] }}">
            <input type="hidden" name="expectedTotal[currency]" value="{{ $result['total']['currency'] }}">
    @else
        <h1>Корзина</h1>
        @php($next = ['create' => 'quantity', 'quantity' => 'pickup', 'pickup' => 'quotes'][$action])
        <form method="post" action="/carts/{{ $result['id'] }}/{{ $next }}">
            <input type="hidden" name="expectedVersion" value="{{ $result['version'] }}">
            @if ($action === 'create')
                <input type="hidden" name="variantId" value="{{ $selected->variantId }}">
                <label>{{ $selected->title }}, шт. <input type="number" name="quantity" min="1" value="1" required></label>
            @elseif ($action === 'quantity')
                <input type="hidden" name="pickupRef[provider]" value="{{ $pickup['provider'] }}">
                <input type="hidden" name="pickupRef[code]" value="{{ $pickup['code'] }}">
                <p>{{ $point->name->resolve('ru') }} · {{ $point->address->city }}, {{ implode(', ', $point->address->lines) }} · {{ $point->openingHours }}</p>
            @else
                <p>Самовывоз выбран</p>
            @endif
    @endif
            @csrf
            <input type="hidden" name="clientKey" value="{{ Illuminate\Support\Str::uuid() }}">
            <div><button type="submit">{{ ['create' => 'Выбрать количество', 'quantity' => 'Заберу здесь', 'pickup' => 'Проверить заказ', 'quotes' => 'Подтвердить заказ'][$action] }}</button></div>
        </form>
@endif
</main></body></html>
