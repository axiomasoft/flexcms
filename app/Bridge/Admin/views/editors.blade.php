<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta charset="utf-8"><title>Редакторы</title></head>
<body>
<main>
    <a href="/admin">Панель сайта</a>
    <h1>Редакторы</h1>
    <p>Редактор может менять страницы и просматривать черновики. Публикация доступна администратору.</p>
    <ul>
        @forelse ($members as $member)
            <li>
                <form method="post" action="/admin/editors/{{ $member->subject_id }}/revoke">
                    @csrf
                    {{ $member->login_key }}
                    <button type="submit">Отозвать доступ</button>
                </form>
            </li>
        @empty
            <li>Редакторов пока нет.</li>
        @endforelse
    </ul>
    <h2>Добавить редактора</h2>
    <form method="post" action="/admin/editors">
        @csrf
        <label>Логин <input name="login_key" maxlength="191" required autocomplete="off"></label>
        <label>Пароль от 12 символов, не более 72 байт
            <input type="password" name="password" minlength="12" maxlength="72" required autocomplete="new-password">
        </label>
        <button type="submit">Добавить редактора</button>
    </form>
</main>
</body>
</html>
