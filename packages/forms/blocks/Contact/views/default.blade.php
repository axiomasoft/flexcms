<section aria-label="{{ $view->heading }}">
    <h2>{{ $view->heading }}</h2>
    @if (isset($view->action))
        <form method="post" action="{{ $view->action }}">
            <input type="hidden" name="_token" value="{{ $view->csrf }}">
            <label>Сообщение <textarea name="text" maxlength="4000" required></textarea></label>
            <label>Тестовый обратный адрес <input name="reply" type="email" maxlength="254" placeholder="visitor@example.test" required></label>
            <button type="submit">Отправить сообщение</button>
        </form>
    @else
        <p>Тестовая форма доступна на опубликованной странице.</p>
    @endif
</section>
