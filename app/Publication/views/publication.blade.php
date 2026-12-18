<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Выпуск и история</title>
    <style>
        body { margin:0; background:#f5f6f8; color:#16283c; font:1rem/1.55 system-ui,sans-serif }
        main { max-width:52rem; margin:auto; padding:1.5rem 1rem; overflow-wrap:anywhere }
        nav, .row { display:flex; flex-wrap:wrap; align-items:center; gap:.75rem }
        section, fieldset { background:white; border:1px solid #cbd5df; padding:1rem; margin:1rem 0; border-radius:.5rem; min-width:0 }
        label { display:block; padding:.45rem 0 }
        a { color:#1254a1 }
        h1,h2,p { margin:.55em 0 }
        legend { font-weight:650 }
        button,select { font:inherit; color:inherit; border:1px solid #8796a8; border-radius:.35rem; padding:.55rem .85rem; background:white }
        button { cursor:pointer }
        .primary { background:#164d83; color:white; border-color:#164d83 }
        :focus-visible { outline:3px solid #ae4600; outline-offset:3px }
        [role=alert] { color:#943516 }
    </style>
</head>
<body>
<main data-admin-shell="true">
    <nav><a href="/admin">Панель</a><a href="/admin/publication">Выпуск и история</a></nav>
    @isset($error)
        <h1>Выпуск не выполнен</h1>
        <p role="alert">
            @if ($status === 409)
                Данные изменились или срок подтверждения истёк. Откройте актуальный состав и пересчитайте изменения.
            @elseif ($error === 'dangling_menu_target')
                Уберите ссылку на снятую страницу в меню и включите обновлённое меню в выпуск.
            @elseif ($status === 410)
                Доступ к изображению отозван. Замените его в редакторе.
            @elseif ($status === 422)
                Проверьте выбранные черновики, общие секции, адреса и ссылки.
            @else
                Действие недоступно.
            @endif
            ({{ $error }})
        </p>
        @if ($status === 409 || $status === 422 || $status === 410)
            <a href="/admin/publication">Пересчитать изменения</a>
        @endif
    @elseif (isset($receipt))
        <h1>Выпуск g{{ $receipt->generation }} подтверждён</h1>
        @if ($receipt->replayed)<p>Повторное подтверждение. Версия уже выпущена.</p>@endif
        <a href="/admin/publication">Открыть историю</a>
    @elseif (isset($candidate))
        <h1>Проверка выпуска g{{ $candidate->nextGeneration }}</h1>
        @if ($restore)<p>Возврат к g{{ $restore }} новым поколением</p>@endif
        <p>Основа g{{ $candidate->baseGeneration ?? 0 }} · Тема {{ $candidate->theme }} · Сборка {{ $candidate->release }}</p>
        <section>
            <h2>Состав изменений</h2>
            @foreach ($review['changes'] as $change)<p>{{ $change }}</p>@endforeach
            @foreach ($candidate->impact->sectionImpacts as $impact)
                <p>{{ $impact['target'] }} · Связано страниц — {{ $impact['linkedPages'] }}, изменится — {{ $impact['changedPages'] }}</p>
            @endforeach
            <p>Изображений в выпуске — {{ count($candidate->manifest->grants) }}</p>
        </section>
        <section>
            <h2>Страницы после выпуска</h2>
            @foreach ($review['pages'] as [$title, $path, $affected])
                <p>{{ $title }} · {{ $path }}
                    @if ($affected) · затронута @endif
                </p>
            @endforeach
            <h2>Меню</h2>
            @forelse ($review['links'] as [$label, $href])
                <p>{{ $label }} → {{ $href }}</p>
            @empty
                <p>Нет ссылок</p>
            @endforelse
        </section>
        <form method="post" action="/admin/publication" class="row">
            @csrf
            <input type="hidden" name="confirm" value="{{ $token }}">
            <button class="primary" type="submit">Подтвердить выпуск</button>
            <a href="/admin/publication">Отменить</a>
        </form>
    @else
        <h1>Выпуск сайта</h1>
        <p>{{ $base ? 'Действующая версия g'.$base->generation.' · '.$base->theme : 'Сайт ещё не опубликован' }}</p>
        <form method="post" action="/admin/publication">
            @csrf
            <input type="hidden" name="base" value="g{{ $base?->generation ?? 0 }}">
            <label>Тема
                <select name="theme">
                    @foreach ($themes as $theme)
                        <option value="{{ $theme }}" @selected($theme === $base?->theme)>{{ $theme }}</option>
                    @endforeach
                </select>
            </label>
            <fieldset>
                <legend>Включить черновики</legend>
                @forelse ($drafts as [$id, $locale, $version, $title, $path])
                    <div class="row">
                        <label><input type="checkbox" name="drafts[]" value="{{ $id }}:{{ $locale }}:{{ $version }}"> {{ $title }} {{ $path }} · {{ $locale }} · d{{ $version }}</label>
                        <a href="/admin/content/editor/{{ $id }}?locale={{ $locale }}">Открыть {{ $title }}</a>
                    </div>
                @empty
                    <p>Нет сохранённых черновиков</p>
                @endforelse
            </fieldset>
            @if ($paths)
                <fieldset>
                    <legend>Снять с публикации</legend>
                    <p>Сначала удалите ссылки на страницу и выберите обновлённое меню для выпуска.</p>
                    @foreach ($paths as [$id, $locale, $revision, $path])
                        <label><input type="checkbox" name="withdraw[]" value="{{ $id }}:{{ $locale }}:{{ $revision }}"> {{ $path }} · {{ $locale }} · r{{ $revision }}</label>
                    @endforeach
                </fieldset>
            @endif
            <button class="primary" type="submit">Рассчитать изменения</button>
        </form>
        <h2>История выпусков</h2>
        @foreach (array_reverse($history) as $item)
            <section>
                <strong>g{{ $item['generation'] }} · {{ $item['theme'] }}</strong>
                <p>{{ $item['created_at'] }} · Автор {{ $item['subject_id'] }}</p>
                <p>{{ implode(' · ', $item['changes']) }}</p>
                @if ($item['generation'] !== $base->generation)
                    <form method="post" action="/admin/publication">
                        @csrf
                        <input type="hidden" name="base" value="g{{ $base->generation }}">
                        <button type="submit" name="restore" value="{{ $item['generation'] }}">Подготовить возврат к g{{ $item['generation'] }}</button>
                    </form>
                @endif
            </section>
        @endforeach
    @endisset
</main>
</body>
</html>
