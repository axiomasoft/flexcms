<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use Closure;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Contracts\PublicBlockPresenter;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Enums\CacheEnvelope;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Publication\Internal\ScopeContext;
use FlexCMS\Publication\Seo\SeoGraphBuilder;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Single-head public page reader (PHP + full Blade HTML document) for M3 (C4/C5/J2/J3/J4).
 * Renders the outer document via Blade layout `publication::layouts.site` (checking theme
 * override `themes/{theme}/layouts/site.blade.php` first, falling back to an escaped HTML5
 * shell only when no layout view is registered). Computes deterministic ETags and emits
 * `public, max-age=60, stale-while-revalidate=300` ONLY on strictly static public pages;
 * fails closed to `private, no-store` whenever any dynamic or revocable-media block is present.
 */
final class ReadPublishedPage
{
    public const string PUBLIC_CACHE_CONTROL = 'public, max-age=60, stale-while-revalidate=300';

    public const string PRIVATE_CACHE_CONTROL = 'private, no-store';

    /** @var list<string> */
    private const array DYNAMIC_BLOCK_PREFIXES = [
        'forms.',
        'store.',
        'shop.',
        'commerce.',
        'cart.',
        'checkout.',
        'chat.',
        'pickup.',
    ];

    private readonly ResolvePage $resolvePage;

    public function __construct(
        private readonly ReleaseRepository $releases,
        private readonly DocumentRepository $documentRows,
        private readonly BlockRegistry $registry,
        private readonly PageCache $cache,
        private readonly ResolveField $resolveField = new ResolveField,
        private readonly RenderPage $renderPage = new RenderPage,
        private readonly ?ExtensionGate $extensionGate = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer,
        private readonly ?ReleaseStore $releaseStore = null,
        private readonly ?PublicBlockPresenter $publicBlocks = null,
        private readonly ?BlockSnapshotRegistry $snapshotRegistry = null,
    ) {
        $fieldPolicy = function_exists('app') && app()->bound(FieldPolicy::class) ? app(FieldPolicy::class) : null;
        $registry = $this->snapshotRegistry ?? (function_exists('app') && app()->bound(BlockSnapshotRegistry::class) ? app(BlockSnapshotRegistry::class) : null);
        $this->resolvePage = new ResolvePage(
            releases: $this->releases,
            documentRows: $this->documentRows,
            registry: $this->registry,
            cache: $this->cache,
            resolveField: $this->resolveField,
            extensionGate: $this->extensionGate,
            authorizer: $this->authorizer,
            releaseStore: $this->releaseStore,
            collectReferences: new CollectPageReferences($registry),
            fieldPolicy: $fieldPolicy,
            snapshotRegistry: $registry,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function handle(
        object $scope,
        ?object $viewer,
        string $rawUri,
        string $requestHost = '',
    ): array {
        return $this->render($scope, $this->resolvePage->handle(
            scope: $scope,
            viewer: $viewer,
            request: new PageRequest($rawUri, $requestHost, 'html'),
        ));
    }

    /**
     * Renders an already-resolved PageView directly (zero extra DB reads or internal HTTP calls).
     *
     * @return array<string, mixed>
     */
    public function renderView(object $scope, PageView $view): array
    {
        return $this->render($scope, $view);
    }

    /** @param Closure(array<string, mixed>): Response $respond */
    public function respond(
        object $scope,
        ?object $viewer,
        string $rawUri,
        string $requestHost,
        Closure $respond,
    ): Response {
        $view = $this->resolvePage->handle($scope, $viewer, new PageRequest($rawUri, $requestHost, 'html'));
        $next = fn (): Response => $respond($this->render($scope, $view));

        return $this->publicBlocks?->respond($scope, $view, $next) ?? $next();
    }

    /**
     * Classifies a rendered PageView into the 3-tier CacheEnvelope:
     * - `ReleaseSnapshot`: strictly static immutable release page (safe for shared public cache + ETag).
     * - `LiveTagged`: data-driven catalog/list blocks without CSRF, revocable media, or closed fields.
     * - `Interactive`: forms/CSRF, cart/checkout, chat, revocable media, closed fields, fallback/error.
     */
    public static function classifyCacheEnvelope(PageView $view, string $fragmentsHtml): CacheEnvelope
    {
        if ($view->status !== 200 || $view->generation === null || ($view->owner !== null && $view->owner !== 'cms.content')) {
            return CacheEnvelope::Interactive;
        }

        if ($view->closedFields !== []) {
            return CacheEnvelope::Interactive;
        }

        if (
            str_contains($fragmentsHtml, 'name="_token"')
            || str_contains($fragmentsHtml, 'csrf-token')
            || str_contains($fragmentsHtml, 'data-csrf')
        ) {
            return CacheEnvelope::Interactive;
        }

        $hasLiveTaggedBlock = false;

        foreach ($view->blocks as $block) {
            $status = (string) ($block['status'] ?? 'ok');
            if ($status !== 'ok' || ($block['fallbackActive'] ?? false) === true) {
                return CacheEnvelope::Interactive;
            }
            if (($block['revocable'] ?? false) === true || ($block['cacheable'] ?? true) === false) {
                return CacheEnvelope::Interactive;
            }

            $type = strtolower((string) ($block['type'] ?? ''));
            if (
                str_starts_with($type, 'forms.')
                || str_starts_with($type, 'cart.')
                || str_starts_with($type, 'checkout.')
                || str_starts_with($type, 'chat.')
            ) {
                return CacheEnvelope::Interactive;
            }

            if (($block['dynamic'] ?? false) === true) {
                $hasLiveTaggedBlock = true;
            }

            foreach (self::DYNAMIC_BLOCK_PREFIXES as $prefix) {
                if (str_starts_with($type, $prefix)) {
                    $hasLiveTaggedBlock = true;
                    break;
                }
            }

            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            if (is_array($data['items'] ?? null) && $data['items'] !== [] && $type !== '') {
                foreach ($data['items'] as $item) {
                    if (is_array($item) && (isset($item['price']) || isset($item['sku']) || isset($item['status']))) {
                        $hasLiveTaggedBlock = true;
                        break;
                    }
                }
            }
        }

        if (str_contains($fragmentsHtml, 'data-dynamic')) {
            $hasLiveTaggedBlock = true;
        }

        return $hasLiveTaggedBlock ? CacheEnvelope::LiveTagged : CacheEnvelope::ReleaseSnapshot;
    }

    /**
     * Checks whether a rendered PageView is safe for shared public HTTP caching.
     * Fails closed to false whenever any dynamic, commerce, form/CSRF, fallback,
     * unavailable, or revocable-media block is present.
     */
    public static function isPubliclyCacheable(PageView $view, string $fragmentsHtml): bool
    {
        return self::classifyCacheEnvelope($view, $fragmentsHtml) === CacheEnvelope::ReleaseSnapshot;
    }

    /**
     * Computes deterministic weak ETag: W/"<generation>-<digest>".
     */
    public static function computeEtag(PageView $view, string $fullHtml): string
    {
        $digest = substr(CanonicalJson::hash([
            'manifestHash' => $view->manifestHash,
            'nodeId' => $view->nodeId,
            'locale' => $view->locale,
            'revision' => $view->revision,
            'release' => $view->release,
            'theme' => $view->theme,
            'htmlSha256' => hash('sha256', $fullHtml),
        ]), 0, 16);

        return sprintf('W/"%d-%s"', (int) $view->generation, $digest);
    }

    /** @return array<string, mixed> */
    private function render(object $scope, PageView $view): array
    {
        $ctx = ScopeContext::from($scope);
        if ($view->status === 301) {
            return [
                'status' => 301,
                'code' => $view->code,
                'location' => $view->location,
                'headers' => $view->headers,
                'releaseNo' => $view->releaseNo,
                'releaseLabel' => $view->releaseLabel,
                'generation' => $view->generation,
                'generationLabel' => $view->generationLabel,
                'owner' => $view->owner,
                'target' => $view->target,
                'html' => '',
            ];
        }

        if ($view->status !== 200) {
            $errorTitle = match ($view->status) {
                410 => 'Page Gone',
                503 => 'Service Temporarily Unavailable',
                default => 'Page Not Found',
            };
            $errorMessage = match ($view->status) {
                410 => 'This page has been permanently removed.',
                503 => 'The site is temporarily unavailable. Please try again shortly.',
                default => 'The requested page could not be found.',
            };
            $safeCode = htmlspecialchars($view->code, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeTitle = htmlspecialchars($errorTitle, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $safeMsg = htmlspecialchars($errorMessage, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $fragment = '<section class="fcms-error" data-status="'.$view->status.'" data-code="'.$safeCode.'">'
                .'<h1>'.$view->status.' — '.$safeTitle.'</h1>'
                .'<p>'.$safeMsg.'</p>'
                .'<p><a href="/">Back to home</a></p>'
                .'</section>';
            $html = $this->renderSiteLayout(
                locale: $ctx->locale,
                canonicalUrl: '',
                seo: ['title' => $errorTitle, 'index' => false],
                styles: [],
                scripts: [],
                menuLinks: [],
                mainFragmentsHtml: $fragment,
                theme: $view->theme !== '' ? $view->theme : 'agency',
                generation: $view->generation,
                blocks: [],
                siteId: $ctx->siteId,
                tokens: [],
            );
            $out = [
                'status' => $view->status,
                'code' => $view->code,
                'headers' => $view->headers + [
                    'X-Content-Type-Options' => 'nosniff',
                    'Referrer-Policy' => 'strict-origin-when-cross-origin',
                    'X-Frame-Options' => 'SAMEORIGIN',
                    'X-Robots-Tag' => 'noindex, nofollow',
                ],
                'releaseNo' => $view->releaseNo,
                'generation' => $view->generation,
                'html' => $html,
            ];
            if ($view->generationLabel !== null) {
                $out['generationLabel'] = $view->generationLabel;
            }

            return $out;
        }

        if ($view->owner !== null && $view->owner !== 'cms.content') {
            return [
                'status' => 200,
                'code' => 'ok',
                'headers' => $view->headers,
                'releaseNo' => $view->releaseNo,
                'generation' => $view->generation,
                'generationLabel' => $view->generationLabel,
                'owner' => $view->owner,
                'target' => $view->target,
                'canonical' => $view->canonical,
                'html' => '',
                'blocks' => [],
            ];
        }

        $rendered = $this->renderPage->handle(
            $scope,
            new PagePresentation(
                pageId: (string) $view->nodeId,
                theme: $view->theme,
                blocks: $this->publicBlocks?->present($scope, $view) ?? $view->presentations,
                registry: $view->pinnedRegistry ?? $this->registry,
            ),
            RenderMode::Public,
        );

        $rawTokens = is_array($view->pinnedManifestAssets['tokens'] ?? null) ? $view->pinnedManifestAssets['tokens'] : [];
        /** @var array<string, scalar> $tokens */
        $tokens = [];
        foreach ($rawTokens as $tk => $tv) {
            if (is_string($tk) && is_scalar($tv)) {
                $tokens[$tk] = $tv;
            }
        }

        $fullHtml = $this->renderSiteLayout(
            locale: (string) $view->locale,
            canonicalUrl: $view->canonical,
            seo: $view->seo,
            styles: $rendered->assets->styles,
            scripts: $rendered->assets->scripts,
            menuLinks: $view->menu,
            mainFragmentsHtml: $rendered->html,
            theme: $view->theme,
            generation: $view->generation,
            blocks: $view->blocks,
            siteId: $ctx->siteId,
            tokens: $tokens,
            globals: $view->globals,
        );

        $etag = self::computeEtag($view, $fullHtml);
        $envelope = self::classifyCacheEnvelope($view, $rendered->html);
        $cacheable = $envelope->allowsSharedCache();
        $headers = $view->headers + [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'X-Frame-Options' => 'SAMEORIGIN',
        ];
        if ($cacheable) {
            $headers['Cache-Control'] = self::PUBLIC_CACHE_CONTROL;
            $headers['ETag'] = $etag;
            $headers['Vary'] = 'Accept-Encoding';
        } else {
            $headers['Cache-Control'] = self::PRIVATE_CACHE_CONTROL;
            unset($headers['ETag']);
        }

        return [
            'status' => 200,
            'code' => 'ok',
            'headers' => $headers,
            'etag' => $cacheable ? $etag : null,
            'cacheable' => $cacheable,
            'cacheEnvelope' => $envelope->value,
            'generation' => $view->generation,
            'generationLabel' => $view->generationLabel,
            'manifestHash' => $view->manifestHash,
            'nodeId' => $view->nodeId,
            'locale' => $view->locale,
            'revision' => $view->revision,
            'revisionLabel' => $view->revisionLabel,
            'canonical' => $view->canonical,
            'seo' => $view->seo,
            'menu' => $view->menu,
            'globals' => $view->globals,
            'release' => $view->release,
            'theme' => $view->theme,
            'assets' => [
                'styles' => $rendered->assets->styles,
                'scripts' => $rendered->assets->scripts,
            ],
            'pinnedManifestAssets' => $view->pinnedManifestAssets,
            'blocks' => $view->blocks,
            'fragmentsHtml' => $rendered->html,
            'html' => $fullHtml,
            'cacheKey' => $view->cacheKey,
            'cacheHit' => $view->cacheHit,
        ];
    }

    /**
     * Renders the outer HTML5 document via Blade layout (`publication::layouts.site`),
     * preferring theme override `themes/{theme}/layouts/site.blade.php` when present
     * and falling back to an escaped HTML5 shell only if no Blade layout is registered yet.
     *
     * @param  array<string, mixed>  $seo
     * @param  list<array<string, mixed>|string>  $styles
     * @param  list<array<string, mixed>|string>  $scripts
     * @param  list<array{menuId: string, label: string, href: string, targetNodeId: ?string, openInNewTab?: bool, children?: list<array{label: string, href: string, targetNodeId: ?string, openInNewTab?: bool}>}>  $menuLinks
     * @param  list<array<string, mixed>>  $blocks
     * @param  array<string, scalar>  $tokens
     * @param  array<string, array<string, mixed>>  $globals
     */
    private function renderSiteLayout(
        string $locale,
        string $canonicalUrl,
        array $seo,
        array $styles,
        array $scripts,
        array $menuLinks,
        string $mainFragmentsHtml,
        string $theme,
        ?int $generation,
        array $blocks,
        string $siteId = '',
        array $tokens = [],
        array $globals = [],
    ): string {
        $title = is_string($seo['title'] ?? null) ? $seo['title'] : '';
        $description = is_string($seo['description'] ?? null) ? $seo['description'] : null;
        $indexable = ! array_key_exists('index', $seo) || (bool) $seo['index'];
        $robots = $indexable ? 'index, follow' : 'noindex, nofollow';
        $canonical = is_string($seo['canonical'] ?? null) && $seo['canonical'] !== '' ? $seo['canonical'] : $canonicalUrl;
        $layout = is_string($seo['layout'] ?? null) && $seo['layout'] !== '' ? $seo['layout'] : 'default';

        $og = array_filter([
            'title' => is_string($seo['ogTitle'] ?? null) && $seo['ogTitle'] !== '' ? $seo['ogTitle'] : $title,
            'description' => is_string($seo['ogDescription'] ?? null) && $seo['ogDescription'] !== '' ? $seo['ogDescription'] : ($description ?? ''),
            'type' => is_string($seo['ogType'] ?? null) && $seo['ogType'] !== '' ? $seo['ogType'] : 'website',
            'url' => $canonical,
            'image' => is_string($seo['ogImage'] ?? null) ? $seo['ogImage'] : '',
        ], static fn (string $v): bool => $v !== '');

        $twitter = array_filter([
            'card' => is_string($seo['twitterCard'] ?? null) && $seo['twitterCard'] !== '' ? $seo['twitterCard'] : (isset($og['image']) ? 'summary_large_image' : 'summary'),
            'title' => $og['title'] ?? '',
            'description' => $og['description'] ?? '',
        ], static fn (string $v): bool => $v !== '');

        $navigation = [];
        $footerNavigation = [];
        foreach ($menuLinks as $item) {
            $entry = [
                'menuId' => $item['menuId'],
                'label' => $item['label'],
                'href' => $item['href'],
                'targetNodeId' => $item['targetNodeId'],
                'current' => $item['href'] === parse_url($canonical, PHP_URL_PATH),
                'openInNewTab' => $item['openInNewTab'] ?? false,
                'children' => $item['children'] ?? [],
            ];
            if ($item['menuId'] === 'footer') {
                $footerNavigation[] = $entry;
            } else {
                $navigation[] = $entry;
            }
        }

        $jsonLd = null;
        if (isset($seo['jsonLd']) && is_array($seo['jsonLd'])) {
            $encoded = json_encode($seo['jsonLd'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
            if (is_string($encoded)) {
                $jsonLd = $encoded;
            }
        } elseif ($indexable && $canonical !== '') {
            $graphBuilder = new SeoGraphBuilder;
            $jsonLd = $graphBuilder->encode($graphBuilder->build(
                canonicalUrl: $canonical,
                locale: $locale,
                title: $title,
                description: $description,
                seo: $seo,
                blocks: $blocks,
                globals: $globals,
            ));
        }

        $hreflangs = is_array($seo['hreflangs'] ?? null) ? $seo['hreflangs'] : [];

        $viewData = [
            'locale' => $locale,
            'siteId' => $siteId,
            'canonical' => $canonical,
            'canonicalUrl' => $canonical,
            'hreflangs' => $hreflangs,
            'jsonLd' => $jsonLd,
            'seo' => $seo,
            'title' => $title,
            'description' => $description,
            'indexable' => $indexable,
            'robots' => $robots,
            'og' => $og,
            'twitter' => $twitter,
            'layout' => $layout,
            'stylesheets' => $styles,
            'styles' => $styles,
            'scripts' => $scripts,
            'tokens' => $tokens,
            'navigation' => $navigation,
            'footerNavigation' => $footerNavigation,
            'menuLinks' => $menuLinks,
            'globals' => $globals,
            'mainFragmentsHtml' => $mainFragmentsHtml,
            'content' => $mainFragmentsHtml,
            'theme' => $theme,
            'generation' => $generation,
            'blocks' => $blocks,
        ];

        if (function_exists('app') && app()->bound('view')) {
            $viewFactory = app('view');
            $safeTheme = preg_replace('/[^a-zA-Z0-9_-]/', '', $theme);
            if (is_string($safeTheme) && $safeTheme !== '') {
                $themeOverrideView = "themes.{$safeTheme}.layouts.site";
                if ($viewFactory->exists($themeOverrideView)) {
                    return $viewFactory->make($themeOverrideView, $viewData)->render();
                }
                if (function_exists('base_path')) {
                    $themeFile = base_path("themes/{$safeTheme}/layouts/site.blade.php");
                    if (is_file($themeFile) && ! is_link($themeFile)) {
                        return $viewFactory->file($themeFile, $viewData)->render();
                    }
                }
            }
            $defaultLayout = __DIR__.'/../../resources/views/layouts/site.blade.php';
            if (is_file($defaultLayout) && ! is_link($defaultLayout)) {
                return $viewFactory->file($defaultLayout, $viewData)->render();
            }
        }

        return $this->renderFallbackDocument(
            locale: $locale,
            canonicalUrl: $canonicalUrl,
            title: $title,
            description: $description,
            robots: $robots,
            styles: $styles,
            menuLinks: $menuLinks,
            mainFragmentsHtml: $mainFragmentsHtml,
        );
    }

    /**
     * Minimal escaped HTML5 shell used ONLY when `publication::layouts.site` is not registered yet.
     *
     * @param  list<array<string, mixed>|string>  $styles
     * @param  list<array{menuId: string, label: string, href: string, targetNodeId: ?string, openInNewTab?: bool, children?: list<array{label: string, href: string, targetNodeId: ?string, openInNewTab?: bool}>}>  $menuLinks
     */
    private function renderFallbackDocument(
        string $locale,
        string $canonicalUrl,
        string $title,
        ?string $description,
        string $robots,
        array $styles,
        array $menuLinks,
        string $mainFragmentsHtml,
    ): string {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $headLines = [
            '<meta charset="utf-8">',
            '<title>'.$e($title).'</title>',
        ];
        if ($description !== null && $description !== '') {
            $headLines[] = '<meta name="description" content="'.$e($description).'">';
        }
        $headLines[] = '<meta name="robots" content="'.$e($robots).'">';
        $headLines[] = '<link rel="canonical" href="'.$e($canonicalUrl).'">';
        foreach ($styles as $style) {
            $href = is_array($style) ? (string) ($style['publicPath'] ?? '') : $style;
            if ($href !== '') {
                $headLines[] = '<link rel="stylesheet" href="'.$e($href).'">';
            }
        }

        $navHtml = '';
        if ($menuLinks !== []) {
            $items = [];
            foreach ($menuLinks as $link) {
                $items[] = '<li><a href="'.$e($link['href']).'">'.$e($link['label']).'</a></li>';
            }
            $navHtml = '<header><nav aria-label="Site navigation"><ul>'.implode('', $items).'</ul></nav></header>';
        }

        return "<!DOCTYPE html>\n"
            .'<html lang="'.$e($locale)."\">\n"
            ."<head>\n    ".implode("\n    ", $headLines)."\n</head>\n"
            ."<body data-site>\n"
            .($navHtml !== '' ? $navHtml."\n" : '')
            ."<main>\n".$mainFragmentsHtml."\n</main>\n"
            ."</body>\n"
            .'</html>';
    }
}
