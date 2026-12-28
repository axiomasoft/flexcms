<!doctype html>
<html lang="ru">
<head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Заказы</title></head>
<body><main>
<a href="/admin">Панель</a>
<h1>Заказы · Тестовые данные</h1>
@forelse ($orders as $order)
    <article>
        <h2>Тестовая покупка · {{ $order['id'] }}</h2>
        <time>{{ $order['date']->format(DATE_ATOM) }}</time>
        @include('storefront::summary', ['terms' => $order['terms']])
        <p>{{ implode(' · ', $order['state']) }}</p>
    </article>
@empty
    <p>Заказов пока нет</p>
@endforelse
</main></body></html>
