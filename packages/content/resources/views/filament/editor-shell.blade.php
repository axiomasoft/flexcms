<!doctype html>
<html lang="{{ $locale ?? app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ app()->has('session.store') ? csrf_token() : '' }}">
    <title>Редактор · {{ $nodeId }}</title>
    @livewireStyles
</head>
<body>
<main class="cms-editor-shell" data-admin-shell="true">
    @includeIf('release-panel::link')
    {!! $editor !!}
</main>
@livewireScripts
</body>
</html>
