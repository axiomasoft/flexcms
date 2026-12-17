<!doctype html>
<html lang="{{ app()->getLocale() }}">
<head><meta name="csrf-token" content="{{ csrf_token() }}"><title>Sites</title>@livewireStyles</head>
<body>
<main>
    <h1>Sites</h1>
    @if (app()->getProvider(\FlexCMS\Extensions\ExtensionsServiceProvider::class))<a href="/admin/extensions">Дополнения</a>@endif
    @if (app()->getProvider(\App\Bridge\Boot\StorefrontServiceProvider::class) && app(\CoreX\Access\Contracts\AccessChecker::class)->allowed(auth()->user(), \FlexCMS\Sites\SitesModule::NODE, 'orders'))
        <a href="/admin/orders">Заказы</a>
    @endif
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
