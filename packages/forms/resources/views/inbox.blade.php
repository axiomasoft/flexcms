<!doctype html><html lang="ru"><head><meta charset="utf-8"><title>Входящие</title></head><body><nav><a href="/admin">Панель сайта</a></nav><h1>Входящие</h1>
@forelse ($messages as $message)
<article><p>{{ $message->body }}</p><p>{{ $message->reply }}</p><form method="post" action="/admin/inbox/{{ $message->receipt }}/delete">@csrf<button type="submit">Удалить сообщение</button></form></article>
@empty
<p>Входящих сообщений нет</p>
@endforelse
</body></html>
