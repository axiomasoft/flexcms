<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use Closure;
use FlexCMS\Content\Contracts\DocumentRepository;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\GenerationRepository;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Contracts\PublicBlockPresenter;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Internal\CanonicalJson;
use FlexCMS\Publication\Internal\PublicationAuthorizer;
use FlexCMS\Publication\Internal\ReleaseStore;
use FlexCMS\Render\Data\BlockRegistry;
use FlexCMS\Render\Data\PagePresentation;
use FlexCMS\Render\RenderMode;
use FlexCMS\Render\RenderPage;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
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
        private readonly GenerationRepository $generations,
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
            generations: $this->generations,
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
        SiteScope $scope,
        Viewer $viewer,
        string $rawUri,
        string $requestHost = '',
    ): array {
        return $this->render($scope, $this->resolvePage->handle(
            scope: $scope,
            viewer: $viewer,
            request: new PageRequest($rawUri, $requestHost, 'html'),
        ));
    }

    /** @param Closure(array<string, mixed>): Response $respond */
    public function respond(
        SiteScope $scope,
        Viewer $viewer,
        string $rawUri,
        string $requestHost,
        Closure $respond,
    ): Response {
        $view = $this->resolvePage->handle($scope, $viewer, new PageRequest($rawUri, $requestHost, 'html'));
        $next = fn (): Response => $respond($this->render($scope, $view));

        return $this->publicBlocks?->respond($scope, $view, $next) ?? $next();
    }

    /**
     * Checks whether a rendered PageView is safe for shared public HTTP caching.
     * Fails closed to false whenever any dynamic, commerce, form/CSRF, fallback,
     * unavailable, or revocable-media block is present.
     */
    public static function isPubliclyCacheable(PageView $view, string $fragmentsHtml): bool
    {
        if ($view->status !== 200 || $view->generation === null || ($view->owner !== null && $view->owner !== 'cms.content')) {
            return false;
        }

        if ($view->closedFields !== []) {
            return false;
        }

        foreach ($view->blocks as $block) {
            $status = (string) ($block['status'] ?? 'ok');
            if ($status !== 'ok' || ($block['fallbackActive'] ?? false) === true) {
                return false;
            }
            if (($block['dynamic'] ?? false) === true || ($block['revocable'] ?? false) === true || ($block['cacheable'] ?? true) === false) {
                return false;
            }

            $type = strtolower((string) ($block['type'] ?? ''));
            foreach (self::DYNAMIC_BLOCK_PREFIXES as $prefix) {
                if (str_starts_with($type, $prefix)) {
                    return false;
                }
            }

            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            if (array_key_exists('image', $data) && $data['image'] !== null) {
                return false;
            }
            if (is_string($data['src'] ?? null) && str_contains($data['src'], '/media/')) {
                return false;
            }
            if (is_array($data['items'] ?? null) && $data['items'] !== [] && $type !== '') {
                foreach ($data['items'] as $item) {
                    if (is_array($item) && (isset($item['price']) || isset($item['sku']) || isset($item['status']))) {
                        return false;
                    }
                }
            }
        }

        if (
            str_contains($fragmentsHtml, '/media/')
            || str_contains($fragmentsHtml, 'name="_token"')
            || str_contains($fragmentsHtml, 'csrf-token')
            || str_contains($fragmentsHtml, 'data-dynamic')
            || str_contains($fragmentsHtml, 'data-csrf')
        ) {
            return false;
        }

        return true;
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
    private function render(SiteScope $scope, PageView $view): array
    {
        if ($view->status === 301) {
            return [
                'status' => 301,
                'code' => $view->code,
                'location' => $view->location,
                'headers' => $view->headers,
                'generation' => $view->generation,
                'generationLabel' => $view->generationLabel,
                'owner' => $view->owner,
                'target' => $view->target,
                'html' => '',
            ];
        }

        if ($view->status !== 200) {
            $out = [
                'status' => $view->status,
                'code' => $view->code,
                'headers' => $view->headers,
                'generation' => $view->generation,
                'html' => '',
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
        );

        $etag = self::computeEtag($view, $fullHtml);
        $cacheable = ! $this->publicBlocks instanceof PublicBlockPresenter && self::isPubliclyCacheable($view, $rendered->html);
        $headers = $view->headers;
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
     * @param  list<array{menuId: string, label: string, href: string, targetNodeId: ?string}>  $menuLinks
     * @param  list<array<string, mixed>>  $blocks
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
    ): string {
        $title = is_string($seo['title'] ?? null) ? $seo['title'] : '';
        $description = is_string($seo['description'] ?? null) ? $seo['description'] : null;
        $indexable = ! array_key_exists('index', $seo) || (bool) $seo['index'];
        $robots = $indexable ? 'index, follow' : 'noindex, nofollow';

        $viewData = [
            'locale' => $locale,
            'canonicalUrl' => $canonicalUrl,
            'seo' => $seo,
            'title' => $title,
            'description' => $description,
            'indexable' => $indexable,
            'robots' => $robots,
            'styles' => $styles,
            'scripts' => $scripts,
            'menuLinks' => $menuLinks,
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
     * @param  list<array{menuId: string, label: string, href: string, targetNodeId: ?string}>  $menuLinks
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
