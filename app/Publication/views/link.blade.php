@if (\App\Publication\PublicationPanel::localDomain(request()->getHost()) && auth()->check()
    && app(\CoreX\Access\Contracts\AccessChecker::class)->allowed(auth()->user(), \FlexCMS\Sites\SitesModule::NODE, 'publish'))
    <a href="/admin/publication">Выпуск и история</a>
@endif
