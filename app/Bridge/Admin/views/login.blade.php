<form method="post" action="/admin/login">
    @csrf
    <label>Логин <input name="login_key" autocomplete="username" required></label>
    <label>Пароль <input type="password" name="password" autocomplete="current-password" required></label>
    <button>Войти</button>
</form>
