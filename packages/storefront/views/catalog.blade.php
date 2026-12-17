<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Каталог · Store</title>
    <style>
        body { margin: 2rem auto; max-width: 62rem; padding: 0 1rem; font: 1rem/1.5 system-ui; color: #172f35 }
        article, details { border: 1px solid #cedbda; border-radius: .6rem; padding: 1rem; margin: 1rem 0 }
        label, input, button, summary { font: inherit }
        label { display: grid; gap: .2rem }
        input, button { padding: .4rem .6rem; border: 1px solid #79918e; border-radius: .3rem }
        button, summary { cursor: pointer; font-weight: 600 }
        button { background: #12534a; color: white }
        button[value=withdraw] { background: white; color: #942e23 }
        div { display: flex; flex-wrap: wrap; gap: 1rem; align-items: end; margin: .8rem 0 }
        [role=status] { background: #e2f6ea; padding: .8rem }
    </style>
</head>
<body><main>
<a href="/admin">Панель</a>
<h1>Каталог · Тестовый магазин</h1>
@isset($message)
    <p role="alert">{{ $message }}</p>
    <a href="/admin/catalog">Вернуться в каталог</a>
@else
@if ($notice !== '')<p role="status">{{ $notice }}</p>@endif
<details @if (!$rows && !$search) open @endif>
    <summary>Добавить товар с двумя вариантами</summary>
    <form method="post" action="/admin/catalog">
        @csrf
        <input type="hidden" name="key" value="{{ Illuminate\Support\Str::uuid() }}">
        <div>
            <label>Название <input name="name" required maxlength="120"></label>
            <label>Адрес после /shop/ <input name="handle" required maxlength="48" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="tea-set"></label>
        </div>
        @foreach (['a', 'b'] as $code)
            <div>
                <label>SKU {{ strtoupper($code) }} <input name="sku_{{ $code }}" required maxlength="64"></label>
                <label>Цена, коп. <input type="number" name="price_{{ $code }}" required min="1" max="999999999"></label>
                <label>Приход, шт. <input type="number" name="stock_{{ $code }}" required min="0" max="999999" value="0"></label>
            </div>
        @endforeach
        <button name="action" value="create">Создать товар</button>
    </form>
</details>
<form method="get" action="/admin/catalog">
    <div><label>Название, SKU или код варианта <input type="search" name="search" value="{{ $search }}" maxlength="120"></label>
        <button>Найти</button> <a href="/admin/catalog">Все варианты</a></div>
</form>
@forelse ($rows as $row)
    <article>
        <h2>{{ $row['name'] }} · {{ $row['sku'] }}</h2>
        <p>{{ $row['alias'] }} · {{ $row['active'] ? 'В продаже' : 'Снят с продажи' }}</p>
        <p>Цена {{ $row['price'] }} коп. · На складе {{ $row['onHand'] }} шт. · Доступно {{ $row['available'] }} шт.</p>
        @if ($row['active'])
            <form method="post" action="/admin/catalog">
                @csrf
                <input type="hidden" name="key" value="{{ Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="alias" value="{{ $row['alias'] }}">
                <div>
                    <label>Цена, коп. <input type="number" name="price" required min="1" max="999999999" value="{{ $row['price'] }}"></label>
                    <label>Добавить, шт. <input type="number" name="stock" required min="0" max="999999" value="0"></label>
                    <button name="action" value="save">Сохранить цену и приход</button>
                </div>
            </form>
            <form method="post" action="/admin/catalog">
                @csrf
                <input type="hidden" name="key" value="{{ Illuminate\Support\Str::uuid() }}">
                <input type="hidden" name="alias" value="{{ $row['alias'] }}">
                <button name="action" value="withdraw">Снять с продажи</button>
            </form>
        @endif
    </article>
@empty
    <p>{{ $search === '' ? 'Добавьте первый товар.' : 'Варианты не найдены.' }}</p>
@endforelse
@endisset
</main></body></html>
