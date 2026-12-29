<!doctype html>
<html lang="{{ $locale ?? 'ru' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? '' }}</title>
    @if (! empty($description))
        <meta name="description" content="{{ $description }}">
    @endif
    @if (! empty($robots))
        <meta name="robots" content="{{ $robots }}">
    @endif
    @if (! empty($canonical))
        <link rel="canonical" href="{{ $canonical }}">
    @endif
    @if (! empty($hreflangs) && is_array($hreflangs))
        @foreach ($hreflangs as $altLocale => $altHref)
            @if (is_string($altLocale) && is_string($altHref) && $altHref !== '')
                <link rel="alternate" hreflang="{{ $altLocale }}" href="{{ $altHref }}">
            @endif
        @endforeach
    @endif
    @if (! empty($og) && is_array($og))
        @foreach ($og as $ogKey => $ogVal)
            @if (is_string($ogKey) && is_string($ogVal) && $ogVal !== '')
                <meta property="og:{{ $ogKey }}" content="{{ $ogVal }}">
            @endif
        @endforeach
    @endif
    @if (! empty($twitter) && is_array($twitter))
        @foreach ($twitter as $twKey => $twVal)
            @if (is_string($twKey) && is_string($twVal) && $twVal !== '')
                <meta name="twitter:{{ $twKey }}" content="{{ $twVal }}">
            @endif
        @endforeach
    @endif
    @if (! empty($themeplyReset))
        <link rel="stylesheet" href="{{ $themeplyReset }}">
    @endif
    @foreach (($stylesheets ?? []) as $stylesheet)
        @if (is_array($stylesheet) && ! empty($stylesheet['href']))
            <link rel="stylesheet" href="{{ $stylesheet['href'] }}"@if (! empty($stylesheet['media'])) media="{{ $stylesheet['media'] }}"@endif>
        @elseif (is_array($stylesheet) && ! empty($stylesheet['publicPath']))
            <link rel="stylesheet" href="{{ $stylesheet['publicPath'] }}"@if (! empty($stylesheet['media'])) media="{{ $stylesheet['media'] }}"@endif>
        @elseif (is_string($stylesheet) && $stylesheet !== '')
            <link rel="stylesheet" href="{{ $stylesheet }}">
        @endif
    @endforeach
    @if (! empty($tokens) && is_array($tokens))
        <style>:root{@foreach ($tokens as $tokenName => $tokenValue)@if (is_string($tokenName) && is_scalar($tokenValue) && preg_match('/^--[a-zA-Z0-9-]+$/', $tokenName) === 1 && preg_match('/[;{}<>]/', (string) $tokenValue) !== 1){{ $tokenName }}:{{ (string) $tokenValue }};@endif @endforeach}</style>
    @endif
    @if (! empty($jsonLd) && is_string($jsonLd))
        <script type="application/ld+json">{!! $jsonLd !!}</script>
    @endif
</head>
<body data-layout="{{ $layout ?? 'default' }}" data-theme="{{ $theme ?? 'agency' }}">
    <a class="skip-to-content" href="#main">{{ ($skipLabel = __('flexcms::public.skip_to_content')) !== 'flexcms::public.skip_to_content' ? $skipLabel : (($fallbackSkip = __('public.skip_to_content')) !== 'public.skip_to_content' ? $fallbackSkip : 'Skip to main content') }}</a>

    <header class="fcms-header">
        <nav class="fcms-nav" aria-label="{{ ($navLabel = __('flexcms::public.site_navigation')) !== 'flexcms::public.site_navigation' ? $navLabel : (($fallbackNav = __('public.site_navigation')) !== 'public.site_navigation' ? $fallbackNav : 'Site navigation') }}">
            <a class="fcms-brand" href="{{ $homeUrl ?? '/' }}">{{ $siteName ?? (($homeLabel = __('flexcms::public.home')) !== 'flexcms::public.home' ? $homeLabel : (($fallbackHome = __('public.home')) !== 'public.home' ? $fallbackHome : 'Home')) }}</a>
            @if (! empty($navigation) && is_array($navigation))
                <ul class="fcms-nav-list">
                    @foreach ($navigation as $item)
                        @if (is_array($item) && isset($item['href'], $item['label']))
                            <li class="fcms-nav-item">
                                <a href="{{ $item['href'] }}"@if (! empty($item['current'])) aria-current="page"@endif @if (! empty($item['openInNewTab'])) target="_blank" rel="noopener noreferrer"@endif>{{ $item['label'] }}</a>
                                @if (! empty($item['children']) && is_array($item['children']))
                                    <ul class="fcms-nav-sublist">
                                        @foreach ($item['children'] as $child)
                                            @if (is_array($child) && isset($child['href'], $child['label']))
                                                <li><a href="{{ $child['href'] }}"@if (! empty($child['openInNewTab'])) target="_blank" rel="noopener noreferrer"@endif>{{ $child['label'] }}</a></li>
                                            @endif
                                        @endforeach
                                    </ul>
                                @endif
                            </li>
                        @endif
                    @endforeach
                </ul>
            @endif
        </nav>
    </header>

    <main id="main" data-site="{{ $siteId ?? '' }}">{!! $content ?? '' !!}</main>

    <footer class="fcms-footer">
        @if (! empty($footerNavigation) && is_array($footerNavigation))
            <nav aria-label="{{ ($footerNavLabel = __('public.footer_navigation')) !== 'public.footer_navigation' ? $footerNavLabel : 'Footer navigation' }}">
                <ul class="fcms-footer-nav">
                    @foreach ($footerNavigation as $item)
                        @if (is_array($item) && isset($item['href'], $item['label']))
                            <li><a href="{{ $item['href'] }}"@if (! empty($item['openInNewTab'])) target="_blank" rel="noopener noreferrer"@endif>{{ $item['label'] }}</a></li>
                        @endif
                    @endforeach
                </ul>
            </nav>
        @endif
        <p>{{ $footerText ?? (($copyLabel = __('flexcms::public.footer_copyright', ['year' => $year ?? date('Y'), 'site' => $siteName ?? ($title ?? '')])) !== 'flexcms::public.footer_copyright' ? $copyLabel : (($fallbackCopy = __('public.footer_copyright', ['year' => $year ?? date('Y'), 'site' => $siteName ?? ($title ?? '')])) !== 'public.footer_copyright' ? $fallbackCopy : '© ' . ($year ?? date('Y')) . ' ' . ($siteName ?? ($title ?? '')))) }}</p>
    </footer>
</body>
</html>
