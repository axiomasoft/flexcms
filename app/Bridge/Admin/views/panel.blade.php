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
    @if (app()->getProvider(\App\Bridge\Boot\StorefrontServiceProvider::class) && app(\CoreX\Access\Contracts\AccessChecker::class)->allowed(auth()->user(), \FlexCMS\Sites\SitesModule::NODE, 'catalog'))
        <a href="/admin/catalog">Каталог</a>
    @endif
    @inject('access', 'FlexCMS\Sites\EditorialAccess')
    @if ($access->canAdminister(auth()->user()))
        @if ($access->canDelegate(auth()->user()))
            <a href="/admin/editors">Редакторы</a>
        @else
            <form method="post" action="/admin/editors/upgrade">
                @csrf
                <button type="submit">Обновить права первого администратора</button>
            </form>
        @endif
    @endif
    @isset($pages)
        @include('content::workspace')
    @endisset
    @if (!empty($nodes))
        <h2>Прежние страницы Sites</h2>
        @foreach ($nodes as $node)
            <a href="/admin/nodes/{{ $node }}">Страница {{ $loop->iteration }}</a>
        @endforeach
    @endif
    {!! $editor ?? '' !!}
</main>
@livewireScripts
</body>
</html>
