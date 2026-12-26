<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Queries;

use Closure;
use FlexCMS\Content\Editing\ResolveField;
use FlexCMS\Content\Internal\DocumentRows;
use FlexCMS\Publication\BlockSnapshotRegistry;
use FlexCMS\Publication\Contracts\ExtensionGate;
use FlexCMS\Publication\Contracts\FieldPolicy;
use FlexCMS\Publication\Contracts\PageCache;
use FlexCMS\Publication\Data\PageRequest;
use FlexCMS\Publication\Data\PageView;
use FlexCMS\Publication\Internal\GenerationRows;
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
 * Delegates page/manifest/grant/entity resolution to ResolvePage (keeping constructor & handle signatures intact)
 * and renders the full HTML5 document via RenderPage.
 */
final class ReadPublishedPage
{
    private readonly ResolvePage $resolvePage;

    public function __construct(
        private readonly GenerationRows $generations,
        private readonly DocumentRows $documentRows,
        private readonly BlockRegistry $registry,
        private readonly PageCache $cache,
        private readonly ResolveField $resolveField = new ResolveField(),
        private readonly RenderPage $renderPage = new RenderPage(),
        private readonly ?object $listPickupPoints = null,
        private readonly ?ExtensionGate $extensionGate = null,
        private readonly PublicationAuthorizer $authorizer = new PublicationAuthorizer(),
        private readonly ?ReleaseStore $releaseStore = null,
        private readonly ?\FlexCMS\Publication\Contracts\PublicBlockPresenter $publicBlocks = null,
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
            listPickupPoints: $this->listPickupPoints,
            extensionGate: $this->extensionGate,
            authorizer: $this->authorizer,
            releaseStore: $this->releaseStore,
            collectReferences: new CollectPageReferences($this->listPickupPoints, $registry),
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

        $fullHtml = $this->assembleHtmlDocument(
            locale: (string) $view->locale,
            canonicalUrl: $view->canonical,
            seo: $view->seo,
            styles: $rendered->assets->styles,
            menuLinks: $view->menu,
            mainFragmentsHtml: $rendered->html,
        );

        return [
            'status' => 200,
            'code' => 'ok',
            'headers' => $view->headers,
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
     * Assembles a full HTML5 document with canonical link, SEO metadata, pinned CSS assets, and navigation (T11-R1-13).
     *
     * @param array<string, mixed> $seo
     * @param list<array<string, mixed>|string> $styles
     * @param list<array{menuId: string, label: string, href: string, targetNodeId: ?string}> $menuLinks
     */
    private function assembleHtmlDocument(
        string $locale,
        string $canonicalUrl,
        array $seo,
        array $styles,
        array $menuLinks,
        string $mainFragmentsHtml,
    ): string {
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $title = is_string($seo['title'] ?? null) ? $seo['title'] : '';
        $description = is_string($seo['description'] ?? null) ? $seo['description'] : null;
        $indexable = !array_key_exists('index', $seo) || (bool) $seo['index'];
        $robots = $indexable ? 'index, follow' : 'noindex, nofollow';

        $headLines = [
            '<meta charset="utf-8">',
            '<title>'.$e($title).'</title>',
        ];
        if ($description !== null && $description !== '') {
            $headLines[] = '<meta name="description" content="'.$e($description).'">';
        }
        $headLines[] = '<meta name="robots" content="'.$robots.'">';
        $headLines[] = '<link rel="canonical" href="'.$e($canonicalUrl).'">';
        foreach ($styles as $style) {
            $href = is_array($style) ? (string) ($style['publicPath'] ?? '') : (string) $style;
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
            ."</html>";
    }
}
