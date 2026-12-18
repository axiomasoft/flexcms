<section aria-label="Страницы Content">
    @includeIf('release-panel::link')
    <h2>Страницы</h2>
    <form method="get" action="/admin">
        <label>Название <input name="title" value="{{ $pageTitle }}"></label>
        <label>Статус <select name="status">
            <option value="">Все</option>
            <option value="draft" @selected($pageStatus === 'draft')>Черновик</option>
            <option value="revision" @selected($pageStatus === 'revision')>Без черновика</option>
        </select></label>
        <button type="submit">Найти</button>
    </form>
    <p>Доступно страниц Content: {{ count($pages) }}</p>
    @forelse ($pages as $page)
        <article data-page="{{ $page['nodeId'] }}">
            <h3>@if ($page['draftVersion'] !== null)<a href="{{ $page['editorUrl'] }}">{{ $page['title'] }}</a>@else{{ $page['title'] }}@endif</h3>
            <p>{{ $page['locale'] }} · {{ $page['path'] ?? 'Адрес недоступен' }}</p>
            <p>{{ $page['draftVersion'] === null ? 'Без черновика' : 'Черновик d'.$page['draftVersion'] }}</p>
            @if ($page['activePath'] !== null)<p data-active-path>Опубликованный адрес: {{ $page['activePath'] }}</p>@endif
            <p>Действующая ревизия: {{ $page['activeRevision'] === null ? 'не опубликована' : 'r'.$page['activeRevision'] }}</p>
            @if ($page['revision'] !== null)<p>Сохранённая ревизия r{{ $page['revision'] }}</p>@endif
            @if ($page['draftVersion'] === null && $canCreatePage)
                <form method="post" action="/admin/content/pages/{{ $page['nodeId'] }}/resume" aria-label="Продолжить от ревизии">
                    @csrf
                    <input type="hidden" name="locale" value="{{ $page['locale'] }}">
                    <input type="hidden" name="revision" value="{{ $page['revision'] }}">
                    <input type="hidden" name="operationKey" value="resume-{{ $creationKey }}">
                    <button type="submit">Продолжить от ревизии r{{ $page['revision'] }}</button>
                </form>
            @endif
        </article>
    @empty
        <p>Страниц пока нет или они не соответствуют поиску.</p>
    @endforelse
    @if ($canCreatePage)
        <form method="post" action="/admin/content/pages" aria-label="Создать страницу">
            @csrf
            <input type="hidden" name="operationKey" value="{{ $creationKey }}">
            <label>Язык <input name="locale" value="{{ $pageLocale }}" required></label>
            <label>Название <input name="title" required maxlength="255"></label>
            <label>Slug <input name="slug" required maxlength="120"></label>
            <label>Description <textarea name="description" maxlength="2000"></textarea></label>
            <label>Индексация <select name="index"><option value="0">Запретить</option><option value="1">Разрешить</option></select></label>
            <button type="submit">Создать страницу</button>
        </form>
    @endif
</section>
