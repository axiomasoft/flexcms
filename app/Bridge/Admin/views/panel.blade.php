<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta name="csrf-token" content="{{ csrf_token() }}"><title>Sites</title>@livewireStyles</head>
<body>
<main>
    <h1>Sites</h1>
    @isset($nodes)
        <p>Доступно страниц: {{ count($nodes) }}</p>
        @foreach ($nodes as $node)
            <a href="/admin/nodes/{{ $node }}">Страница {{ $loop->iteration }}</a>
        @endforeach
    @endisset
    {!! $editor ?? '' !!}
</main>
@livewireScripts
</body>
</html>
