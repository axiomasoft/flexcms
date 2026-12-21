<!doctype html>
<html lang="ru">
<head><meta charset="utf-8"><title>Дополнения</title></head>
<body>
<main>
    <h1>Дополнения сайта {{ $site->siteId }}</h1>
    @foreach ($offers as [$purchase, $action, $confirmation])
        <form method="post" action="/admin/extensions/{{ $action }}">
            @csrf
            <h2>{{ $purchase->package_id }} {{ $purchase->version }}</h2>
            <p>{{ $purchase->publisher }} · {{ $purchase->grant_id }} · {{ $purchase->profile }} · extension.v1</p>
            <input type="hidden" name="confirmation" value="{{ $confirmation }}">
            @if ($action === 'install')
                <p>Блок станет доступен редактору. Для показа нужна публикация.</p>
                <button>Установить</button>
            @else
                <p>Опубликованный блок заменится резервным видом. Значения сохранятся.</p>
                <button>Отключить</button>
            @endif
        </form>
    @endforeach
    <h2>Мои заявки</h2>
    @foreach ($requests as $row)
        <p>{{ $row->operation_key }} · {{ $row->stage }}
        @if ($row->stage === 'requested')
            Ожидает исполнителя <code>php artisan flex:extensions:run --once</code>
        @elseif ($row->stage === 'enabled')
            Доступно редактору
        @elseif ($row->stage === 'rejected')
            Отказ · {{ $row->error_code }}
        @endif
        </p>
    @endforeach
    <a href="/admin/extensions">Обновить</a>
</main>
</body>
</html>
