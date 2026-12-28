<!doctype html>
<html lang="{{ $locale ?? 'ru' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title ?? '' }}</title>
    @if (! empty($description))
        <meta name="description" content="{{ $description }}">
    @endif
    @if (! empty($canonical))
        <link rel="canonical" href="{{ $canonical }}">
    @endif
    @if (! empty($themeplyReset))
        <link rel="stylesheet" href="{{ $themeplyReset }}">
    @endif
    @foreach (($stylesheets ?? []) as $stylesheet)
        @if (is_array($stylesheet) && ! empty($stylesheet['href']))
            <link rel="stylesheet" href="{{ $stylesheet['href'] }}"@if (! empty($stylesheet['media'])) media="{{ $stylesheet['media'] }}"@endif>
        @elseif (is_string($stylesheet) && $stylesheet !== '')
            <link rel="stylesheet" href="{{ $stylesheet }}">
        @endif
    @endforeach
    @if (! empty($tokens) && is_array($tokens))
        <style>:root{@foreach ($tokens as $tokenName => $tokenValue)@if (is_string($tokenName) && is_scalar($tokenValue) && preg_match('/^--[a-zA-Z0-9-]+$/', $tokenName) === 1 && preg_match('/[;{}<>]/', (string) $tokenValue) !== 1){{ $tokenName }}:{{ (string) $tokenValue }};@endif @endforeach}</style>
    @endif
</head>
<body>
    <a class="skip-to-content" href="#main">{{ ($skipLabel = __('flexcms::public.skip_to_content')) !== 'flexcms::public.skip_to_content' ? $skipLabel : (($fallbackSkip = __('public.skip_to_content')) !== 'public.skip_to_content' ? $fallbackSkip : 'Skip to main content') }}</a>

    <header>
        <nav aria-label="{{ ($navLabel = __('flexcms::public.site_navigation')) !== 'flexcms::public.site_navigation' ? $navLabel : (($fallbackNav = __('public.site_navigation')) !== 'public.site_navigation' ? $fallbackNav : 'Site navigation') }}">
            <a href="{{ $homeUrl ?? '/' }}">{{ $siteName ?? (($homeLabel = __('flexcms::public.home')) !== 'flexcms::public.home' ? $homeLabel : (($fallbackHome = __('public.home')) !== 'public.home' ? $fallbackHome : 'Home')) }}</a>
            @if (! empty($navigation) && is_array($navigation))
                <ul>
                    @foreach ($navigation as $item)
                        @if (is_array($item) && isset($item['href'], $item['label']))
                            <li><a href="{{ $item['href'] }}"@if (! empty($item['current'])) aria-current="page"@endif>{{ $item['label'] }}</a></li>
                        @endif
                    @endforeach
                </ul>
            @endif
        </nav>
    </header>

    <main id="main" data-site="{{ $siteId ?? '' }}">{!! $content ?? '' !!}</main>

    <footer>
        <p>{{ $footerText ?? (($copyLabel = __('flexcms::public.footer_copyright', ['year' => $year ?? date('Y'), 'site' => $siteName ?? ($title ?? '')])) !== 'flexcms::public.footer_copyright' ? $copyLabel : (($fallbackCopy = __('public.footer_copyright', ['year' => $year ?? date('Y'), 'site' => $siteName ?? ($title ?? '')])) !== 'public.footer_copyright' ? $fallbackCopy : '© ' . ($year ?? date('Y')) . ' ' . ($siteName ?? ($title ?? '')))) }}</p>
    </footer>
</body>
</html>
